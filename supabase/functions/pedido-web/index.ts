// Recibe el webhook "Pedido creado" de WooCommerce (cronicaelsubsuelo.com) y lo guarda como pedido de origen Web.
// Seguridad: valida la firma HMAC-SHA256 (cabecera X-WC-Webhook-Signature) con el secreto WC_WEBHOOK_SECRET.
// Sin firma válida no se crea nada. La clave de servicio la inyecta Supabase; no está en este archivo.
import { createClient } from "https://esm.sh/@supabase/supabase-js@2";

const enc = new TextEncoder();
const SITIO = "cronicaelsubsuelo.com";

async function firmaOk(cuerpo: string, firma: string, secreto: string) {
  const key = await crypto.subtle.importKey("raw", enc.encode(secreto), { name: "HMAC", hash: "SHA-256" }, false, ["sign"]);
  const mac = new Uint8Array(await crypto.subtle.sign("HMAC", key, enc.encode(cuerpo)));
  const esperado = btoa(String.fromCharCode(...mac));
  if (esperado.length !== firma.length) return false;
  let r = 0;
  for (let i = 0; i < esperado.length; i++) r |= esperado.charCodeAt(i) ^ firma.charCodeAt(i);
  return r === 0;
}
const meta = (o: any, ...claves: string[]) => {
  for (const k of claves) {
    const m = (o.meta_data || []).find((x: any) => x.key === k || x.key === "_" + k || x.key === "billing_" + k || x.key === "_billing_" + k);
    if (m && m.value !== "" && m.value != null) return String(m.value);
  }
  return "";
};
const PROVINCIAS: Record<string, string> = { "EC-A": "Azuay", "EC-B": "Bolívar", "EC-F": "Cañar", "EC-C": "Carchi", "EC-H": "Chimborazo", "EC-X": "Cotopaxi", "EC-O": "El Oro", "EC-E": "Esmeraldas", "EC-W": "Galápagos", "EC-G": "Guayas", "EC-I": "Imbabura", "EC-L": "Loja", "EC-R": "Los Ríos", "EC-M": "Manabí", "EC-S": "Morona Santiago", "EC-N": "Napo", "EC-D": "Orellana", "EC-Y": "Pastaza", "EC-P": "Pichincha", "EC-SE": "Santa Elena", "EC-SD": "Santo Domingo de los Tsáchilas", "EC-U": "Sucumbíos", "EC-T": "Tungurahua", "EC-Z": "Zamora Chinchipe" };
const provincia = (code: string) => PROVINCIAS[code] || code;
const norm = (t: string) => t.normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();

Deno.serve(async (req) => {
  if (req.method !== "POST") return new Response("ok", { status: 200 });
  const secreto = Deno.env.get("WC_WEBHOOK_SECRET") ?? "";
  if (!secreto) return new Response("falta configurar el secreto", { status: 500 });
  const cuerpo = await req.text();
  const firma = req.headers.get("x-wc-webhook-signature") ?? "";
  if (!firma || !(await firmaOk(cuerpo, firma, secreto))) return new Response("firma no válida", { status: 401 });
  if (!cuerpo.trim().startsWith("{")) return new Response("ok", { status: 200 }); // ping de prueba de WooCommerce

  const o = JSON.parse(cuerpo);
  if (!o.id) return new Response("sin pedido", { status: 200 });
  const b = o.billing || {}, sh = (o.shipping && o.shipping.address_1) ? o.shipping : b;
  const cant = (o.line_items || []).reduce((a: number, l: any) => a + (Number(l.quantity) || 0), 0) || 1;
  const libros = (o.line_items || []).reduce((a: number, l: any) => a + Number(l.total || 0), 0);
  const envioWc = Number(o.shipping_total || 0);
  const metodoEnvio = norm((o.shipping_lines || []).map((s: any) => s.method_title).join(" "));
  const tipoMeta = norm(meta(o, "tipo_entrega", "cronica_delivery_method"));
  const ciudad = norm(sh.city || "");
  let tipo = "provincia";
  if (tipoMeta.includes("retiro") || metodoEnvio.includes("retiro") || metodoEnvio.includes("recoger")) tipo = "retiro";
  else if (tipoMeta.includes("quito") || ciudad.includes("quito")) tipo = "quito";
  const cedula = meta(o, "cedula", "wc_shipping/cronica/cedula", "wc_billing/cronica/cedula", "cedula_ruc", "ci");
  const referencia = meta(o, "referencia", "wc_shipping/cronica/referencia", "wc_billing/cronica/referencia") || o.customer_note || "";
  const secundaria = meta(o, "calle_secundaria", "wc_shipping/cronica/calle2", "wc_billing/cronica/calle2") || sh.address_2 || "";
  const nombre = `${b.first_name || ""} ${b.last_name || ""}`.trim();
  // Regla fija: Quito $3, fuera de Quito $7, retiro $0. Si la tienda cobró otra cosa, manda la regla y se avisa en observaciones.
  const envio = tipo === "retiro" ? 0 : tipo === "quito" ? 3 : 7;
  // El webhook "Pedido creado" puede llegar antes de que WooCommerce calcule el envío (shipping_total = 0); solo se avisa si cobró un valor distinto y mayor a 0.
  const avisoEnvio = envioWc > 0 && Math.abs(envioWc - envio) > 0.001 ? `[Web cobró envío $${envioWc.toFixed(2)}; en plataforma va $${envio}] ` : "";

  const dest: Record<string, unknown> = { mismo: true, modo: "domicilio" };
  if (tipo === "retiro") { dest.retira = nombre; dest.retiraCed = cedula; }
  else {
    Object.assign(dest, {
      cedula, provincia: provincia(sh.state || ""), ciudad: sh.city || "", parroquia: meta(o, "sector"),
      calle: sh.address_1 || "", secundaria, ref: referencia,
    });
  }

  let clave = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY") ?? "";
  if (!clave) { // proyectos con claves nuevas: SUPABASE_SECRET_KEYS = {"default":"sb_secret_..."}
    try { const k = JSON.parse(Deno.env.get("SUPABASE_SECRET_KEYS") ?? "{}"); clave = k.default ?? Object.values(k)[0] ?? ""; } catch (_) { /* sin clave */ }
  }
  if (!clave) return new Response("falta la clave de servicio", { status: 500 });
  const sb = createClient(Deno.env.get("SUPABASE_URL")!, clave, { auth: { persistSession: false } });

  // Comprobante: si el cliente subió un archivo en el sitio, se copia al almacenamiento privado de la plataforma.
  let foto: string | null = null;
  const url = meta(o, "comprobante_url", "cronica_drive_proof_url", "wc_other/cronica/comprobante_url", "comprobante");
  if (/^https:\/\//.test(url)) {
    try {
      const u = new URL(url);
      if (u.hostname === SITIO || u.hostname.endsWith("." + SITIO)) {
        const r = await fetch(u);
        const blob = await r.blob();
        if (r.ok && blob.size > 0 && blob.size <= 10 * 1024 * 1024) {
          const ext = (u.pathname.split(".").pop() || "jpg").toLowerCase().replace(/[^a-z0-9]/g, "").slice(0, 5) || "jpg";
          const ruta = `web/${o.id}-${crypto.randomUUID().slice(0, 8)}.${ext}`;
          const up = await sb.storage.from("comprobantes").upload(ruta, blob, { contentType: blob.type || undefined });
          if (!up.error) foto = ruta;
        }
      }
    } catch (_) { /* si falla, queda el enlace original */ }
  }

  const { error } = await sb.rpc("crear_pedido_web", {
    p_datos: {
      wcId: String(o.id), tipo, nombre, nombres: (b.first_name || "").trim(), apellidos: (b.last_name || "").trim(), cedula, tel: b.phone || "", email: b.email || "", cant,
      precio: cant ? Math.round((libros / cant) * 100) / 100 : 0, envio, total: Math.round((libros + envio) * 100) / 100,
      metodo: o.payment_method_title || "Transferencia", comp: meta(o, "comprobante_num", "wc_other/cronica/comprobante_num", "comprobante_numero"),
      foto, fotoUrl: url, obs: avisoEnvio + (o.customer_note || ""), dest, revisar: true,
    },
  });
  if (error) return new Response(error.message, { status: 500 }); // WooCommerce reintenta
  return new Response("ok", { status: 200 });
});
