if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * Crónica EL SUBSUELO — Compra paso a paso en /comprar/
 * Pantalla propia, simple y grande (pensada para personas poco tecnológicas):
 *   1. ¿Cuántos y cómo lo recibes?  2. Tus datos  3. Pago  4. Revisar y confirmar
 * Usa la API de la tienda de WooCommerce para crear el pedido, así que los campos,
 * validaciones, metas y el webhook a la plataforma siguen funcionando igual.
 * Necesita el fragmento "Crónica - Campos plataforma" (campos cronica/* y subida de comprobante).
 */

/* Interruptor: true = /finalizar-compra/ lleva a /comprar/ (el checkout antiguo queda en /finalizar-compra/?clasico=1) */
if ( ! defined( 'SUBSUELO_COMPRA_REDIRIGIR' ) ) { define( 'SUBSUELO_COMPRA_REDIRIGIR', true ); }

function subsuelo_compra_producto() { return (int) apply_filters( 'subsuelo_compra_producto', 256 ); }
function subsuelo_compra_ruta_actual() {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	return trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
}

add_action( 'template_redirect', function () {
	if ( is_admin() || wp_doing_ajax() || ! function_exists( 'WC' ) ) { return; }
	$ruta     = subsuelo_compra_ruta_actual();
	$comprar  = trim( (string) wp_parse_url( home_url( '/comprar/' ), PHP_URL_PATH ), '/' );
	if ( $ruta === $comprar ) { subsuelo_compra_pagina(); exit; }
	if ( SUBSUELO_COMPRA_REDIRIGIR ) {
		$rutas = array( trim( (string) wp_parse_url( wc_get_checkout_url(), PHP_URL_PATH ), '/' ), 'finalizar-compra', 'checkout' );
		if ( in_array( $ruta, $rutas, true ) && empty( $_GET['clasico'] ) ) { wp_safe_redirect( home_url( '/comprar/' ) ); exit; }
	}
}, 1 );

/* ---- Prepara el carrito (1 producto, cantidad elegida), la entrega y la ciudad; devuelve totales y nonces ---- */
add_action( 'wp_ajax_subsuelo_preparar', 'subsuelo_compra_preparar' );
add_action( 'wp_ajax_nopriv_subsuelo_preparar', 'subsuelo_compra_preparar' );
function subsuelo_compra_preparar() {
	if ( ! function_exists( 'WC' ) ) { wp_send_json_error( array( 'message' => 'La tienda no está disponible.' ), 500 ); }
	if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) { wc_load_cart(); }
	if ( WC()->session && ! WC()->session->has_session() ) { WC()->session->set_customer_session_cookie( true ); }
	$entrega = ( isset( $_POST['entrega'] ) && 'retiro' === $_POST['entrega'] ) ? 'retiro' : 'envio';
	$cant    = max( 1, min( 20, absint( isset( $_POST['cantidad'] ) ? $_POST['cantidad'] : 1 ) ) );
	$state   = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
	$city    = isset( $_POST['city'] ) ? sanitize_text_field( wp_unslash( $_POST['city'] ) ) : '';
	if ( 'retiro' === $entrega ) { $state = 'EC-P'; $city = 'Quito'; }
	WC()->session->set( 'subsuelo_entrega', $entrega );
	if ( WC()->customer ) {
		foreach ( array( 'billing', 'shipping' ) as $g ) {
			WC()->customer->{"set_{$g}_country"}( 'EC' );
			WC()->customer->{"set_{$g}_state"}( $state );
			WC()->customer->{"set_{$g}_city"}( $city );
		}
		WC()->customer->save();
	}
	$pid = subsuelo_compra_producto(); $hay = false;
	foreach ( WC()->cart->get_cart() as $k => $it ) {
		if ( ! $hay && (int) $it['product_id'] === $pid ) { WC()->cart->set_quantity( $k, $cant, false ); $hay = true; }
		else { WC()->cart->remove_cart_item( $k ); }
	}
	if ( ! $hay ) { WC()->cart->add_to_cart( $pid, $cant ); }
	WC()->cart->calculate_totals();
	$envio = 0; foreach ( WC()->cart->get_fees() as $f ) { $envio += (float) $f->amount; }
	wp_send_json_success( array(
		'subtotal'  => (float) WC()->cart->get_subtotal(),
		'envio'     => $envio,
		'total'     => (float) WC()->cart->get_total( 'edit' ),
		'nonceApi'  => wp_create_nonce( 'wc_store_api' ),
		'nonceComp' => wp_create_nonce( 'subsuelo_comprobante' ),
	) );
}

/* Sector o barrio (Quito) → meta "sector", que la plataforma usa como parroquia */
add_action( 'woocommerce_store_api_checkout_order_processed', function ( $order ) {
	$s = (string) ( $order->get_shipping_address_2() ?: $order->get_billing_address_2() );
	if ( '' !== $s ) { $order->update_meta_data( 'sector', $s ); $order->save(); }
}, 6 );

function subsuelo_compra_pagina() {
	status_header( 200 ); nocache_headers();
	$p      = wc_get_product( subsuelo_compra_producto() );
	$img    = ( $p && $p->get_image_id() ) ? wp_get_attachment_image_url( $p->get_image_id(), 'medium' ) : '';
	$bacs   = get_option( 'woocommerce_bacs_accounts', array() );
	$a      = ( is_array( $bacs ) && ! empty( $bacs[0] ) ) ? $bacs[0] : array();
	$cant = 1;
	if ( WC()->cart ) { foreach ( WC()->cart->get_cart() as $it ) { if ( (int) $it['product_id'] === subsuelo_compra_producto() ) { $cant = max( 1, min( 20, (int) $it['quantity'] ) ); } } }
	$cfg = array(
		'cantCarrito' => $cant,
		'precio'    => $p ? (float) $p->get_price() : 25,
		'titulo'    => 'El Subsuelo',
		'autor'     => 'Ricardo Hidalgo Ottolenghi',
		'img'       => $img ? $img : '',
		'ajax'      => admin_url( 'admin-ajax.php' ),
		'checkout'  => rest_url( 'wc/store/v1/checkout' ),
		'inicio'    => home_url( '/' ),
		'terminos'  => get_privacy_policy_url(),
		'provincias'=> WC()->countries->get_states( 'EC' ),
		'banco'     => array(
			'banco'  => ! empty( $a['bank_name'] ) ? $a['bank_name'] : 'Banco Pichincha',
			'titular'=> 'Librería UTE', /* el campo "nombre de cuenta" de WooCommerce dice "Ahorros": no se usa */
			'tipo'   => 'Ahorros',
			'cuenta' => ! empty( $a['account_number'] ) ? $a['account_number'] : '2216258624',
			'ruc'    => '1792928702001',
		),
	);
	$json = wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo str_replace( '__CFG__', $json, subsuelo_compra_html() ); // phpcs:ignore
}

function subsuelo_compra_html() {
	return <<<'HTML'
<!DOCTYPE html>
<html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>Comprar El Subsuelo</title>
<style>
:root{--azul:#0C2835;--amarillo:#F2C200;--fondo:#F3F1EC;--blanco:#fff;--linea:#D9D5CC;--texto:#17201F;--suave:#5B6460;--ok:#1E7B4B;--mal:#B3261E}
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;background:var(--fondo);color:var(--texto);font:18px/1.45 Arial,Helvetica,sans-serif}
button,input,select{font:inherit;color:inherit}
.top{background:var(--azul);color:#fff}
.top .in{max-width:760px;margin:0 auto;padding:12px 18px;display:flex;align-items:center;justify-content:space-between;gap:12px}
.logo{color:var(--amarillo);font-weight:900;letter-spacing:.5px;text-decoration:none;font-size:20px}
.seg{font-size:15px;opacity:.85;display:flex;align-items:center;gap:6px}
.res{position:sticky;top:0;z-index:5;background:var(--blanco);border-bottom:1px solid var(--linea);box-shadow:0 2px 10px rgba(0,0,0,.05)}
.res .in{max-width:760px;margin:0 auto;padding:10px 18px;display:flex;align-items:center;gap:14px}
.res img{width:46px;height:62px;object-fit:cover;border-radius:4px;background:#ddd;flex:none}
.res .q{flex:1;min-width:0}.res .q b{display:block;font-size:17px}.res .q span{color:var(--suave);font-size:15px;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.res .tot{text-align:right}.res .tot small{display:block;color:var(--suave);font-size:13px;text-transform:uppercase;letter-spacing:.5px}.res .tot b{font-size:26px;color:var(--azul)}
main{max-width:760px;margin:0 auto;padding:18px 18px 130px}
.pasos{display:flex;justify-content:space-between;list-style:none;margin:6px 0 22px;padding:0;counter-reset:p;position:relative}
.pasos:before{content:"";position:absolute;top:19px;left:12%;right:12%;height:3px;background:var(--linea)}
.pasos li{flex:1;text-align:center;font-size:14px;color:var(--suave);position:relative}
.pasos li i{display:flex;width:40px;height:40px;margin:0 auto 6px;border-radius:50%;background:var(--fondo);border:3px solid var(--linea);align-items:center;justify-content:center;font-style:normal;font-weight:700;font-size:17px;color:var(--suave)}
.pasos li.hecho i{background:var(--ok);border-color:var(--ok);color:#fff}
.pasos li.aqui i{background:var(--amarillo);border-color:var(--azul);color:var(--azul)}
.pasos li.aqui{color:var(--azul);font-weight:700}
h1{font-size:28px;line-height:1.2;margin:0 0 6px;color:var(--azul)}
.sub{margin:0 0 20px;color:var(--suave)}
h2{font-size:20px;margin:26px 0 12px;color:var(--azul)}
.cant{display:flex;align-items:center;gap:0;background:var(--blanco);border:2px solid var(--linea);border-radius:14px;width:max-content;overflow:hidden}
.cant button{width:64px;height:60px;border:0;background:var(--blanco);font-size:30px;font-weight:700;color:var(--azul);cursor:pointer}
.cant button:disabled{color:#bbb;cursor:default}
.cant output{min-width:110px;text-align:center;font-size:22px;font-weight:700}
.opts{display:grid;gap:12px}
.opt{display:flex;align-items:center;gap:16px;width:100%;text-align:left;background:var(--blanco);border:2px solid var(--linea);border-radius:16px;padding:16px 18px;cursor:pointer;min-height:84px}
.opt:hover{border-color:var(--azul)}
.opt .ic{flex:none;width:52px;height:52px;border-radius:12px;background:var(--fondo);display:flex;align-items:center;justify-content:center;color:var(--azul)}
.opt .ic svg{width:30px;height:30px}
.opt .tx{flex:1}.opt .tx b{display:block;font-size:19px}.opt .tx span{color:var(--suave);font-size:15px}
.opt .pr{font-weight:700;font-size:19px;white-space:nowrap}
.opt .ck{flex:none;width:30px;height:30px;border-radius:50%;border:2px solid var(--linea)}
.opt.si{border-color:var(--azul);background:#FFFBEA;box-shadow:0 0 0 3px var(--amarillo) inset}
.opt.si .ck{background:var(--azul);border-color:var(--azul);position:relative}
.opt.si .ck:after{content:"";position:absolute;left:9px;top:4px;width:7px;height:14px;border:solid #fff;border-width:0 3px 3px 0;transform:rotate(45deg)}
.campos{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.f{display:flex;flex-direction:column;gap:6px}.f.w{grid-column:1/-1}
.f label{font-weight:700;font-size:17px}
.f small{color:var(--suave);font-size:14px}
.f input,.f select{height:58px;border:2px solid var(--linea);border-radius:12px;padding:0 14px;background:var(--blanco);font-size:19px;width:100%}
.f input:focus,.f select:focus,button:focus-visible{outline:3px solid var(--amarillo);outline-offset:1px;border-color:var(--azul)}
.f.err input,.f.err select{border-color:var(--mal)}
.f .em{color:var(--mal);font-size:15px;font-weight:700;display:none}.f.err .em{display:block}
.nota{background:var(--blanco);border:2px solid var(--linea);border-radius:16px;padding:16px 18px;display:flex;gap:14px;align-items:flex-start}
.nota svg{flex:none;width:28px;height:28px;color:var(--azul)}
.banco{background:var(--azul);color:#fff;border-radius:18px;padding:8px 18px}
.banco .fila{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid rgba(255,255,255,.15)}
.banco .fila:last-child{border:0}
.banco .fila span{display:block;font-size:14px;opacity:.75}.banco .fila b{font-size:20px;letter-spacing:.3px;word-break:break-all}
.cp{flex:none;border:2px solid var(--amarillo);background:transparent;color:var(--amarillo);border-radius:999px;padding:8px 16px;font-weight:700;font-size:16px;cursor:pointer}
.cp.ok{background:var(--amarillo);color:var(--azul)}
.monto{display:flex;justify-content:space-between;align-items:center;background:#FFFBEA;border:2px solid var(--amarillo);border-radius:16px;padding:14px 18px;margin-bottom:14px}
.monto b{font-size:30px;color:var(--azul)}
.subir{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;width:100%;min-height:150px;border:3px dashed var(--azul);border-radius:18px;background:var(--blanco);cursor:pointer;padding:18px;text-align:center}
.subir svg{width:44px;height:44px;color:var(--azul)}
.subir b{font-size:20px;color:var(--azul)}.subir span{color:var(--suave);font-size:15px}
.vista{display:flex;gap:16px;align-items:center;background:var(--blanco);border:2px solid var(--ok);border-radius:18px;padding:14px}
.vista img{width:110px;height:140px;object-fit:cover;border-radius:8px;background:#eee}
.vista .pdf{width:110px;height:140px;border-radius:8px;background:#eee;display:flex;align-items:center;justify-content:center;font-weight:700;color:var(--azul)}
.vista b{color:var(--ok);display:block;font-size:19px;margin-bottom:6px}
.lnk{background:none;border:0;color:var(--azul);text-decoration:underline;font-weight:700;cursor:pointer;padding:6px 0;font-size:17px}
.o{display:flex;align-items:center;gap:12px;color:var(--suave);margin:18px 0}.o:before,.o:after{content:"";flex:1;height:1px;background:var(--linea)}
.rev{background:var(--blanco);border:2px solid var(--linea);border-radius:16px;padding:4px 18px;margin-bottom:14px}
.rev .fila{display:flex;justify-content:space-between;gap:12px;padding:14px 0;border-bottom:1px solid var(--linea)}
.rev .fila:last-child{border:0}
.rev .fila span{color:var(--suave);font-size:15px;display:block}.rev .fila div{min-width:0}
.rev .fila p{margin:2px 0 0;word-break:break-word}
.rev .fila .tt{font-size:24px;font-weight:700;color:var(--azul)}.rev .fila b{font-size:19px}
.aviso{background:#FDECEA;border:2px solid var(--mal);color:var(--mal);border-radius:14px;padding:14px 16px;font-weight:700;margin-bottom:16px;display:none}
.aviso.ver{display:block}
.pie{position:fixed;left:0;right:0;bottom:0;background:var(--blanco);border-top:1px solid var(--linea);box-shadow:0 -4px 16px rgba(0,0,0,.06);z-index:6}
.pie .in{max-width:760px;margin:0 auto;padding:12px 18px calc(12px + env(safe-area-inset-bottom));display:flex;gap:12px}
.btn{height:62px;border-radius:999px;border:2px solid var(--azul);background:var(--blanco);color:var(--azul);font-weight:700;font-size:19px;padding:0 24px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px}
.btn.pri{flex:1;background:var(--amarillo);border-color:var(--amarillo);color:var(--azul)}
.btn.pri:hover{filter:brightness(.96)}
.btn[disabled]{opacity:.6;cursor:wait}
.legal{font-size:14px;color:var(--suave);margin-top:14px}.legal a{color:var(--suave)}
.listo{text-align:center;padding:30px 0}
.listo .ok{width:92px;height:92px;border-radius:50%;background:var(--ok);margin:0 auto 18px;display:flex;align-items:center;justify-content:center}
.listo .ok svg{width:52px;height:52px;color:#fff}
.listo .num{display:inline-block;background:var(--blanco);border:2px dashed var(--azul);border-radius:12px;padding:10px 20px;font-size:24px;font-weight:700;color:var(--azul);margin:10px 0 20px}
.pasos2{text-align:left;background:var(--blanco);border-radius:16px;padding:6px 18px;border:2px solid var(--linea);margin:0 0 22px}
.pasos2 div{display:flex;gap:14px;padding:12px 0;border-bottom:1px solid var(--linea)}.pasos2 div:last-child{border:0}
.pasos2 i{flex:none;width:30px;height:30px;border-radius:50%;background:var(--amarillo);color:var(--azul);font-style:normal;font-weight:700;display:flex;align-items:center;justify-content:center}
.toast{position:fixed;left:50%;bottom:100px;transform:translateX(-50%);background:var(--azul);color:#fff;padding:12px 20px;border-radius:999px;font-weight:700;opacity:0;transition:opacity .2s;pointer-events:none;z-index:9}
.toast.ver{opacity:1}
.cargando{display:inline-block;width:20px;height:20px;border:3px solid currentColor;border-right-color:transparent;border-radius:50%;animation:g .7s linear infinite}
@keyframes g{to{transform:rotate(360deg)}}
@media(max-width:560px){
  body{font-size:17px}h1{font-size:24px}
  .campos{grid-template-columns:1fr}
  .pasos li{font-size:12px}
  .res .tot b{font-size:22px}
  .opt{padding:14px;gap:12px}.opt .ic{width:44px;height:44px}.opt .tx b{font-size:18px}
  .btn{padding:0 18px}
}
</style></head>
<body>
<header class="top"><div class="in"><a class="logo" href="#" id="aInicio">EL SUBSUELO</a><span class="seg"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>Compra segura</span></div></header>
<div class="res" id="res"></div>
<main>
  <ol class="pasos" id="pasos"></ol>
  <div class="aviso" id="aviso" role="alert"></div>
  <section id="paso"></section>
</main>
<nav class="pie" id="pie"><div class="in"><button class="btn" id="bAtras" type="button">← Atrás</button><button class="btn pri" id="bSig" type="button">Continuar →</button></div></nav>
<div class="toast" id="toast"></div>
<script>
(function(){
var C=__CFG__;
var $=function(s){return document.querySelector(s)};
var ICO={
 casa:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg>',
 camion:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 6h13v10H1z"/><path d="M14 9h4l4 4v3h-8"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/></svg>',
 tienda:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16l-1 5H5z"/><path d="M5 9v11h14V9"/><path d="M9 20v-5h6v5"/></svg>',
 foto:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h3l2-3h6l2 3h3v13H4z"/><circle cx="12" cy="13" r="4"/></svg>',
 info:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-5M12 8h.01"/></svg>',
 check:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5 9-10"/></svg>'
};
var ENT={quito:{t:'Envío a mi casa en Quito',s:'Por Servientrega, a tu dirección',ic:'casa'},otra:{t:'Envío a otra ciudad',s:'Por Servientrega a todo el Ecuador',ic:'camion'},retiro:{t:'Lo retiro en Librería UTE',s:'En Quito · presentas tu cédula',ic:'tienda'}};
var CLAVE='subsuelo_compra_v1';
var S={paso:1,cant:1,entrega:'',d:{}},N={api:'',comp:''},enviando=false;
try{var g=JSON.parse(localStorage.getItem(CLAVE)||'null');if(g&&g.d)S=g;}catch(e){}
if(S.paso>4)S.paso=1;if(!S.entrega&&S.paso===1&&C.cantCarrito>1)S.cant=C.cantCarrito;
function guardar(){try{localStorage.setItem(CLAVE,JSON.stringify(S))}catch(e){}}
function esc(t){var d=document.createElement('div');d.textContent=t==null?'':String(t);return d.innerHTML}
function usd(n){return '$'+(Math.round(n*100)/100).toFixed(2)}
function envio(){if(S.entrega==='retiro'||!S.entrega)return 0;if(S.entrega==='quito')return 3;return (S.d.provincia==='EC-P'&&/quito/i.test(S.d.ciudad||''))?3:7}
function total(){return C.precio*S.cant+envio()}
function toast(t){var e=$('#toast');e.textContent=t;e.classList.add('ver');clearTimeout(e._t);e._t=setTimeout(function(){e.classList.remove('ver')},1800)}
function aviso(t){var e=$('#aviso');e.textContent=t||'';e.classList.toggle('ver',!!t);if(t)e.scrollIntoView({behavior:'smooth',block:'center'})}
function prov(c){return (C.provincias&&C.provincias[c])||c||''}
function lugar(){if(S.entrega==='retiro')return 'Retiro en Librería UTE';if(S.entrega==='quito')return 'Envío en Quito';if(S.entrega==='otra')return 'Envío a '+(S.d.ciudad?S.d.ciudad:'otra ciudad');return 'Elige cómo recibirlo'}

function resumen(){
  $('#res').innerHTML='<div class="in">'+(C.img?'<img src="'+esc(C.img)+'" alt="">':'')+'<div class="q"><b>'+esc(C.titulo)+' · '+S.cant+(S.cant===1?' libro':' libros')+'</b><span>'+esc(lugar())+(S.entrega?' · envío '+(envio()?usd(envio()):'gratis'):'')+'</span></div><div class="tot"><small>Total</small><b>'+usd(total())+'</b></div></div>';
}
function progreso(){
  var L=['Entrega','Tus datos','Pago','Confirmar'];
  $('#pasos').innerHTML=L.map(function(l,i){var n=i+1;return '<li class="'+(n<S.paso?'hecho':n===S.paso?'aqui':'')+'"><i>'+(n<S.paso?'✓':n)+'</i>'+l+'</li>'}).join('');
  $('#pasos').style.display=S.paso>4?'none':'';
}
function campo(id,lab,o){o=o||{};var v=S.d[id]||'';
  return '<div class="f'+(o.w?' w':'')+'" data-f="'+id+'"><label for="'+id+'">'+lab+'</label>'+(o.ayuda?'<small>'+o.ayuda+'</small>':'')+
  '<input id="'+id+'" name="'+id+'" value="'+esc(v)+'"'+(o.tipo?' type="'+o.tipo+'"':' type="text"')+(o.modo?' inputmode="'+o.modo+'"':'')+(o.ac?' autocomplete="'+o.ac+'"':'')+(o.ph?' placeholder="'+esc(o.ph)+'"':'')+(o.max?' maxlength="'+o.max+'"':'')+'>'+
  '<span class="em">'+(o.err||'Completa este dato')+'</span></div>';
}

/* ---------- Pasos ---------- */
function p1(){
  return '<h1>Compra tu libro</h1><p class="sub">Elige cuántos libros quieres y cómo te llegan.</p>'+
  '<h2>¿Cuántos libros?</h2><div class="cant"><button type="button" id="menos" aria-label="Uno menos"'+(S.cant<=1?' disabled':'')+'>−</button><output id="nCant">'+S.cant+'</output><button type="button" id="mas" aria-label="Uno más"'+(S.cant>=20?' disabled':'')+'>+</button></div>'+
  '<p class="sub" style="margin-top:8px">'+usd(C.precio)+' cada libro</p>'+
  '<h2>¿Cómo quieres recibirlo?</h2><div class="opts">'+['quito','otra','retiro'].map(function(k){var e=ENT[k],pr=k==='quito'?'+ $3':k==='otra'?'+ $7':'Gratis';
    return '<button type="button" class="opt'+(S.entrega===k?' si':'')+'" data-ent="'+k+'" aria-pressed="'+(S.entrega===k)+'"><span class="ic">'+ICO[e.ic]+'</span><span class="tx"><b>'+e.t+'</b><span>'+e.s+'</span></span><span class="pr">'+pr+'</span><span class="ck"></span></button>'}).join('')+'</div>';
}
function p2(){
  var h='<h1>Tus datos</h1><p class="sub">'+(S.entrega==='retiro'?'Los usamos para avisarte y para entregarte el libro.':'Los necesita Servientrega para llevarte el libro.')+'</p>'+
  '<div class="campos">'+campo('nombre','Nombre',{ac:'given-name',ph:'Ej: María'})+campo('apellido','Apellido',{ac:'family-name',ph:'Ej: Torres'})+
  campo('cedula','Número de cédula',{modo:'numeric',max:13,ph:'10 números',err:'Escribe tu cédula completa (10 números)'})+campo('cel','Celular',{tipo:'tel',modo:'tel',ac:'tel',ph:'09XXXXXXXX',err:'Escribe tu celular (10 números)'})+
  campo('correo','Correo electrónico',{w:1,tipo:'email',modo:'email',ac:'email',ph:'nombre@correo.com',err:'Revisa tu correo, parece incompleto'})+'</div>';
  if(S.entrega==='retiro'){
    h+='<h2>Dónde lo retiras</h2><div class="nota">'+ICO.tienda+'<div><b>Librería UTE · Quito</b><br>Te avisaremos cuando tu libro esté listo. Al retirarlo presenta tu cédula.</div></div>';
  }else{
    h+='<h2>¿A dónde te lo enviamos?</h2><div class="campos">';
    if(S.entrega==='otra'){
      var ops='<option value="">Elige tu provincia</option>'+Object.keys(C.provincias||{}).map(function(k){return '<option value="'+esc(k)+'"'+(S.d.provincia===k?' selected':'')+'>'+esc(C.provincias[k])+'</option>'}).join('');
      h+='<div class="f" data-f="provincia"><label for="provincia">Provincia</label><select id="provincia" name="provincia">'+ops+'</select><span class="em">Elige tu provincia</span></div>'+campo('ciudad','Ciudad',{ac:'address-level2',ph:'Ej: Cuenca'});
    }
    h+=campo('calle','Calle principal',{w:1,ac:'address-line1',ph:'Ej: Av. Amazonas'})+
       campo('calle2','Número y calle secundaria',{w:1,ph:'Ej: N24-12 y Colón'})+
       (S.entrega==='quito'?campo('sector','Sector o barrio',{w:1,ph:'Ej: La Carolina'}):'')+
       campo('ref','Referencia para encontrar tu casa',{w:1,ph:'Ej: edificio blanco junto a la farmacia',err:'Escribe una referencia (por ejemplo, un lugar cercano)'})+'</div>';
  }
  return h;
}
function p3(){
  var B=C.banco,f=function(l,v,c){return '<div class="fila"><div><span>'+l+'</span><b>'+esc(v)+'</b></div>'+(c?'<button type="button" class="cp" data-copy="'+esc(v)+'">Copiar</button>':'')+'</div>'};
  var h='<h1>Paga por transferencia</h1><p class="sub">Haz la transferencia desde tu banco y luego envíanos el comprobante aquí.</p>'+
  '<div class="monto"><span>Valor a transferir</span><b>'+usd(total())+'</b></div>'+
  '<div class="banco">'+f('Banco',B.banco)+f('Tipo de cuenta',B.tipo)+f('Número de cuenta',B.cuenta,1)+f('A nombre de',B.titular,1)+f('RUC',B.ruc,1)+'</div>'+
  '<h2>Envíanos tu comprobante</h2>';
  if(S.d.compUrl){
    h+='<div class="vista">'+(/\.pdf$/i.test(S.d.compUrl)?'<div class="pdf">PDF</div>':'<img src="'+esc(S.d.compUrl)+'" alt="Comprobante">')+'<div><b>✓ Comprobante recibido</b><span>'+esc(S.d.compName||'')+'</span><br><button type="button" class="lnk" id="cambiar">Cambiar foto</button></div></div>';
  }else{
    h+='<label class="subir" for="archivo" id="zona">'+ICO.foto+'<b>Subir foto del comprobante</b><span>Toca aquí y elige la foto o captura de tu transferencia</span></label>';
  }
  h+='<input type="file" id="archivo" accept="image/*,application/pdf" hidden>'+
  '<div class="o">o si prefieres</div>'+
  '<div class="campos">'+campo('compNum','Escribe el número de comprobante',{w:1,modo:'numeric',ph:'Ej: 123456789'})+'</div>';
  return h;
}
function p4(){
  var d=S.d,dir=S.entrega==='retiro'?'Librería UTE, Quito':[d.calle,d.calle2,d.sector,S.entrega==='otra'?d.ciudad+', '+prov(d.provincia):'Quito'].filter(Boolean).join(', ');
  var fila=function(l,v,p){return '<div class="fila"><div><span>'+l+'</span><p>'+v+'</p></div>'+(p?'<button type="button" class="lnk" data-ir="'+p+'">Cambiar</button>':'')+'</div>'};
  return '<h1>Revisa tu pedido</h1><p class="sub">Si todo está bien, confirma. Si algo está mal, toca “Cambiar”.</p>'+
  '<div class="rev">'+fila('Libros',S.cant+' × '+esc(C.titulo),1)+fila('Entrega',esc(ENT[S.entrega].t),1)+fila(S.entrega==='retiro'?'Lugar de retiro':'Dirección',esc(dir)+(d.ref&&S.entrega!=='retiro'?'<br><small>Ref.: '+esc(d.ref)+'</small>':''),2)+
  fila('A nombre de',esc((d.nombre||'')+' '+(d.apellido||''))+'<br><small>C.I. '+esc(d.cedula)+' · '+esc(d.cel)+'</small><br><small>'+esc(d.correo)+'</small>',2)+
  fila('Comprobante',d.compUrl?'✓ Foto enviada':'N.º '+esc(d.compNum),3)+'</div>'+
  '<div class="rev"><div class="fila"><span>Libros</span><span>'+usd(C.precio*S.cant)+'</span></div><div class="fila"><span>Envío</span><span>'+(envio()?usd(envio()):'Gratis')+'</span></div><div class="fila"><b>Total pagado</b><span class="tt">'+usd(total())+'</span></div></div>'+
  '<p class="legal">Al confirmar aceptas nuestros términos y la '+(C.terminos?'<a href="'+esc(C.terminos)+'" target="_blank" rel="noopener">política de privacidad</a>':'política de privacidad')+'.</p>';
}
function p5(){
  var o=S.ok||{};
  return '<div class="listo"><div class="ok">'+ICO.check+'</div><h1>¡Gracias, '+esc(o.nombre||'')+'!</h1><p class="sub">Recibimos tu pedido.</p><div class="num">Pedido N.º '+esc(o.id||'')+'</div>'+
  '<div class="pasos2"><div><i>1</i><span>Revisamos tu transferencia.</span></div>'+(o.retiro?'<div><i>2</i><span>Te avisamos cuando tu libro esté listo en Librería UTE.</span></div><div><i>3</i><span>Lo retiras presentando tu cédula.</span></div>':'<div><i>2</i><span>Enviamos tu libro por Servientrega.</span></div><div><i>3</i><span>Te llega a la dirección que nos diste.</span></div>')+'</div>'+
  '<a class="btn pri" style="text-decoration:none;max-width:340px;margin:0 auto" href="'+esc(C.inicio)+'">Volver al inicio</a></div>';
}

function pintar(){
  aviso('');resumen();progreso();
  $('#paso').innerHTML=[p1,p2,p3,p4,p5][S.paso-1]();
  $('#pie').style.display=S.paso>4?'none':'';
  $('#bAtras').style.display=S.paso>1?'':'none';
  $('#bSig').innerHTML=S.paso===4?'Confirmar mi pedido':'Continuar →';
  window.scrollTo(0,0);guardar();
}

/* ---------- Validación ---------- */
function marcar(id,mal){var f=document.querySelector('[data-f="'+id+'"]');if(f)f.classList.toggle('err',!!mal);return !mal}
function leer(){document.querySelectorAll('#paso input[name],#paso select[name]').forEach(function(i){S.d[i.name]=i.value.trim()})}
function valido(){
  aviso('');
  if(S.paso===1){if(!S.entrega){aviso('Elige cómo quieres recibir el libro.');return false}return true}
  leer();var d=S.d,ok=true,dig=function(v){return (v||'').replace(/\D/g,'')};
  if(S.paso===2){
    ok=marcar('nombre',(d.nombre||'').length<2)&ok;ok=marcar('apellido',(d.apellido||'').length<2)&ok;
    var c=dig(d.cedula);ok=marcar('cedula',!(c.length===10||c.length===13))&ok;
    ok=marcar('cel',dig(d.cel).length<9)&ok;
    ok=marcar('correo',!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(d.correo||''))&ok;
    if(S.entrega!=='retiro'){
      if(S.entrega==='otra'){ok=marcar('provincia',!d.provincia)&ok;ok=marcar('ciudad',(d.ciudad||'').length<2)&ok}
      ok=marcar('calle',(d.calle||'').length<3)&ok;ok=marcar('calle2',(d.calle2||'').length<2)&ok;
      if(S.entrega==='quito')ok=marcar('sector',(d.sector||'').length<2)&ok;
      ok=marcar('ref',(d.ref||'').length<5)&ok;
    }
    if(!ok){var e=document.querySelector('.f.err input,.f.err select');if(e){e.focus();e.scrollIntoView({behavior:'smooth',block:'center'})}}
    return !!ok;
  }
  if(S.paso===3){if(!S.d.compUrl&&!(S.d.compNum||'').trim()){aviso('Sube la foto del comprobante o escribe su número.');return false}return true}
  return true;
}

/* ---------- Servidor ---------- */
function estado(){var st='',ci='';if(S.entrega==='quito'){st='EC-P';ci='Quito'}else if(S.entrega==='otra'){st=S.d.provincia||'';ci=S.d.ciudad||''}return {st:st,ci:ci}}
function preparar(){
  var e=estado(),fd=new FormData();fd.append('action','subsuelo_preparar');fd.append('entrega',S.entrega==='retiro'?'retiro':'envio');fd.append('cantidad',S.cant);fd.append('state',e.st);fd.append('city',e.ci);
  return fetch(C.ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(!j||!j.success)throw new Error((j&&j.data&&j.data.message)||'No se pudo preparar el pedido.');N.api=j.data.nonceApi;N.comp=j.data.nonceComp;return j.data});
}
function achicar(file){
  return new Promise(function(res){
    if(!/^image\/(jpeg|png|webp)$/.test(file.type)||file.size<1500000)return res(file);
    var img=new Image(),u=URL.createObjectURL(file);
    img.onload=function(){var m=1800,w=img.width,h=img.height,k=Math.min(1,m/Math.max(w,h)),c=document.createElement('canvas');c.width=Math.round(w*k);c.height=Math.round(h*k);c.getContext('2d').drawImage(img,0,0,c.width,c.height);URL.revokeObjectURL(u);
      c.toBlob(function(b){res(b?new File([b],(file.name||'comprobante').replace(/\.\w+$/,'')+'.jpg',{type:'image/jpeg'}):file)},'image/jpeg',.85)};
    img.onerror=function(){res(file)};img.src=u;
  });
}
function subir(file){
  if(!file)return;
  if(!/^(image\/|application\/pdf)/.test(file.type)){aviso('Ese archivo no es una foto ni un PDF. Elige la foto del comprobante.');return}
  var z=$('#zona');if(z)z.innerHTML='<span class="cargando"></span><b>Subiendo tu comprobante…</b><span>Espera unos segundos</span>';
  (N.comp?Promise.resolve():preparar()).then(function(){return achicar(file)}).then(function(f){
    if(f.size>5*1024*1024)throw new Error('La foto es muy pesada. Prueba con una captura de pantalla.');
    var fd=new FormData();fd.append('action','subsuelo_subir_comprobante');fd.append('nonce',N.comp);fd.append('archivo',f,f.name||'comprobante.jpg');
    return fetch(C.ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()});
  }).then(function(j){
    if(!j||!j.success)throw new Error((j&&j.data&&j.data.message)||'No se pudo subir el comprobante.');
    leer();S.d.compUrl=j.data.url;S.d.compName=file.name||'';pintar();toast('Comprobante recibido');
  }).catch(function(e){pintar();aviso(e.message||'No se pudo subir el comprobante. Intenta de nuevo.')});
}
function confirmar(){
  if(enviando)return;enviando=true;var b=$('#bSig');b.disabled=true;b.innerHTML='<span class="cargando"></span> Enviando tu pedido…';
  var d=S.d,e=estado(),ret=S.entrega==='retiro',dig=function(v){return (v||'').replace(/\D/g,'')};
  var dir={first_name:d.nombre,last_name:d.apellido,company:'',address_1:ret?'Retiro en Librería UTE':d.calle,address_2:ret?'':(S.entrega==='quito'?d.sector:''),city:e.ci,state:e.st,postcode:'',country:'EC',phone:dig(d.cel),
    'cronica/cedula':dig(d.cedula),'cronica/calle2':ret?'':d.calle2,'cronica/referencia':ret?'':d.ref};
  var cuerpo={billing_address:Object.assign({email:d.correo},dir),shipping_address:dir,payment_method:'bacs',payment_data:[],customer_note:'',
    additional_fields:{'cronica/entrega':ret?'retiro':'envio','cronica/comprobante_num':d.compUrl?(d.compNum||''):(d.compNum||''),'cronica/comprobante_url':d.compUrl||''}};
  preparar().then(function(){
    return fetch(C.checkout,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Nonce':N.api},body:JSON.stringify(cuerpo)});
  }).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})}).then(function(x){
    if(!x.ok||!x.j||!x.j.order_id){var m=(x.j&&x.j.message)||'No se pudo confirmar el pedido.';throw new Error(m.replace(/<[^>]+>/g,''))}
    S.ok={id:x.j.order_id,nombre:d.nombre,retiro:ret};S.paso=5;pintar();try{localStorage.removeItem(CLAVE)}catch(e){}
  }).catch(function(err){aviso((err.message||'No se pudo confirmar el pedido.')+' Revisa tus datos o intenta de nuevo.')}).then(function(){enviando=false;b.disabled=false;if(S.paso===4)b.innerHTML='Confirmar mi pedido'});
}

/* ---------- Eventos ---------- */
document.addEventListener('click',function(ev){
  var t=ev.target.closest('button,a');if(!t)return;
  if(t.id==='aInicio'){ev.preventDefault();location.href=C.inicio;return}
  if(t.dataset.ent){S.entrega=t.dataset.ent;pintar();preparar().catch(function(){});return}
  if(t.id==='mas'||t.id==='menos'){S.cant=Math.max(1,Math.min(20,S.cant+(t.id==='mas'?1:-1)));pintar();return}
  if(t.dataset.copy){var v=t.dataset.copy,hecho=function(){t.textContent='Copiado';t.classList.add('ok');setTimeout(function(){t.textContent='Copiar';t.classList.remove('ok')},1600)};
    if(navigator.clipboard&&window.isSecureContext)navigator.clipboard.writeText(v).then(hecho,function(){});else{var a=document.createElement('textarea');a.value=v;document.body.appendChild(a);a.select();try{document.execCommand('copy')}catch(e){}a.remove();hecho()}return}
  if(t.id==='cambiar'){$('#archivo').click();return}
  if(t.dataset.ir){S.paso=+t.dataset.ir;pintar();return}
  if(t.id==='bAtras'){leer();S.paso=Math.max(1,S.paso-1);pintar();return}
  if(t.id==='bSig'){
    if(!valido())return;
    if(S.paso===4){confirmar();return}
    S.paso++;pintar();if(S.paso===3)preparar().catch(function(){});
  }
});
document.addEventListener('change',function(ev){
  if(ev.target.id==='archivo'){subir(ev.target.files[0]);ev.target.value='';return}
  if(ev.target.name){leer();marcar(ev.target.name,false);guardar();if(ev.target.name==='provincia'||ev.target.name==='ciudad')resumen()}
});
document.addEventListener('input',function(ev){if(ev.target.name){var f=ev.target.closest('.f');if(f)f.classList.remove('err');}});
document.addEventListener('keydown',function(ev){if(ev.key==='Enter'&&ev.target.tagName==='INPUT'){ev.preventDefault();$('#bSig').click()}});
pintar();preparar().catch(function(){});
})();
</script>
</body></html>
HTML;
}
