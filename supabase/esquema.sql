-- EL SUBSUELO — base de datos para Supabase. Pegar completo en SQL Editor y ejecutar (Run).
-- Se puede ejecutar más de una vez sin dañar datos.

create table if not exists public.perfiles (
  id uuid primary key references auth.users(id) on delete cascade,
  nombre text not null,
  email text,
  rol text not null default 'VENTAS' check (rol in ('ADMIN','VENTAS','LIBRERIA')),
  activo boolean not null default false,
  creado_en timestamptz not null default now()
);
create table if not exists public.pedidos (
  cod text primary key,
  datos jsonb not null,
  creado_en timestamptz not null default now(),
  act timestamptz not null default now()
);
create sequence if not exists public.pedidos_seq;
create table if not exists public.config (
  id int primary key check (id = 1),
  precio numeric not null default 0 check (precio >= 0)
);
insert into public.config (id, precio) values (1, 0) on conflict (id) do nothing;

create or replace function public.mi_rol() returns text
language sql stable security definer set search_path = public as $$
  select rol from perfiles where id = auth.uid() and activo
$$;
create or replace function public.ahora_iso() returns text
language sql stable as $$
  select to_char(now() at time zone 'utc', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"')
$$;

-- Crear pedido: el servidor asigna código, precio, valor de envío, total, fecha y autor.
create or replace function public.crear_pedido(p_datos jsonb) returns jsonb
language plpgsql security definer set search_path = public as $$
declare
  v_rol text := mi_rol(); v_tipo text := p_datos->>'tipo'; v_cant int; v_precio numeric; v_env numeric;
  v_cod text; v_ahora text := ahora_iso(); d jsonb;
begin
  if v_rol is null then raise exception 'Tu cuenta no tiene acceso.'; end if;
  if coalesce(v_tipo,'') not in ('retiro','quito','provincia') then raise exception 'Elige el tipo de entrega.'; end if;
  if coalesce(trim(p_datos->>'nombre'),'') = '' or coalesce(trim(p_datos->>'tel'),'') = '' then raise exception 'Faltan el nombre o el teléfono del comprador.'; end if;
  v_cant := (p_datos->>'cant')::int;
  if v_cant is null or v_cant < 1 then raise exception 'La cantidad de libros debe ser mayor a cero.'; end if;
  select precio into v_precio from config where id = 1;
  if coalesce(v_precio,0) <= 0 then raise exception 'El administrador debe definir el precio del libro en Accesos.'; end if;
  if v_tipo = 'retiro' then v_env := 0;
    if coalesce(trim(p_datos#>>'{dest,retiraCed}'),'') = '' then raise exception 'Falta la cédula de quien retira.'; end if;
  elsif v_tipo = 'quito' then v_env := 3;
  else v_env := 7;
  end if;
  if coalesce(trim(p_datos->>'metodo'),'') = '' then raise exception 'Falta el método de pago.'; end if;
  if coalesce(p_datos->>'origen','') not in ('pauta','presencial') then raise exception 'Elige el origen: pauta o compra presencial.'; end if;
  if length(regexp_replace(coalesce(p_datos->>'cedula',''),'\D','','g')) not in (10,13) then raise exception 'Escribe la cédula (10 números) o RUC (13 números) del comprador.'; end if;
  if coalesce(p_datos->>'email','') !~ '^[^\s@]+@[^\s@]+\.[^\s@]{2,}$' then raise exception 'Escribe un correo válido del comprador.'; end if;

  v_cod := case v_tipo when 'retiro' then 'RET' when 'quito' then 'UIO' else 'PRV' end
           || '-' || to_char(now() at time zone 'America/Guayaquil', 'DDMM')
           || '-' || lpad(nextval('pedidos_seq')::text, 3, '0');
  d := jsonb_build_object(
    'cod', v_cod, 'tipo', v_tipo, 'estado', 'ingresado', 'origen', p_datos->>'origen',
    'nombre', trim(p_datos->>'nombre'), 'tel', trim(p_datos->>'tel'), 'cant', v_cant,
    'cedula', regexp_replace(p_datos->>'cedula','\D','','g'), 'email', lower(trim(p_datos->>'email')),
    'nombres', trim(coalesce(p_datos->>'nombres','')), 'apellidos', trim(coalesce(p_datos->>'apellidos','')),
    'precio', v_precio, 'envio', v_env, 'total', v_cant * v_precio + v_env,
    'metodo', p_datos->>'metodo', 'comp', coalesce(p_datos->>'comp',''), 'foto', p_datos->'foto',
    'obs', coalesce(p_datos->>'obs',''), 'dest', coalesce(p_datos->'dest','{}'::jsonb),
    'guia', '', 'alertas', '[]'::jsonb,
    't', jsonb_build_object('ingresado', v_ahora), 'por', jsonb_build_object('ingresado', auth.uid()),
    'creadoPor', auth.uid());
  insert into pedidos (cod, datos) values (v_cod, d);
  return d;
end $$;

-- Toda modificación de un pedido pasa por aquí: valida rol, estado y deja fecha y autor.
create or replace function public.accion_pedido(p_cod text, p_accion text, p_datos jsonb default '{}'::jsonb) returns jsonb
language plpgsql security definer set search_path = public as $$
declare
  v_rol text := mi_rol(); d jsonb; est text; tipo text; nuevo text; al jsonb;
  v_ahora text := ahora_iso(); uid uuid := auth.uid(); v_cant int; v_env numeric;
  lib boolean;
begin
  if v_rol is null then raise exception 'Tu cuenta no tiene acceso.'; end if;
  lib := v_rol in ('LIBRERIA','ADMIN');
  select datos into d from pedidos where cod = p_cod for update;
  if d is null then raise exception 'No existe el pedido %.', p_cod; end if;
  est := d->>'estado'; tipo := d->>'tipo';

  if p_accion = 'alerta' then
    if est = 'cancelado' then raise exception 'El pedido está cancelado.'; end if;
    if coalesce(trim(p_datos->>'txt'),'') = '' then raise exception 'Describe qué pasó.'; end if;
    if exists (select 1 from jsonb_array_elements(coalesce(d->'alertas','[]'::jsonb)) a where not (a ? 'fin')) then
      raise exception 'El pedido ya tiene una alerta activa.'; end if;
    d := jsonb_set(d, '{alertas}', coalesce(d->'alertas','[]'::jsonb) || jsonb_build_array(jsonb_build_object('t', v_ahora, 'txt', trim(p_datos->>'txt'), 'por', uid)));
  elsif p_accion = 'editar' then
    if not lib and not (est = 'ingresado' and d->>'creadoPor' = uid::text) then raise exception 'Solo la librería o el administrador corrigen este pedido.'; end if;
    if est in ('enviado','retirado','cancelado') then raise exception 'Un pedido enviado, retirado o cancelado ya no se corrige.'; end if;
    d := d || coalesce((select jsonb_object_agg(e.key, e.value) from jsonb_each(p_datos) e
                        where e.key in ('nombre','tel','cant','metodo','comp','obs','dest','foto','cedula','email','nombres','apellidos')), '{}'::jsonb);
    v_cant := (d->>'cant')::int;
    if v_cant is null or v_cant < 1 then raise exception 'La cantidad de libros debe ser mayor a cero.'; end if;
    if coalesce(trim(d->>'nombre'),'') = '' or coalesce(trim(d->>'tel'),'') = '' then raise exception 'Faltan el nombre o el teléfono del comprador.'; end if;
    if tipo = 'provincia' then v_env := 7;
    elsif tipo = 'quito' then v_env := 3; else v_env := 0;
      if coalesce(trim(d#>>'{dest,retiraCed}'),'') = '' then raise exception 'Falta la cédula de quien retira.'; end if;
    end if;
    d := d || jsonb_build_object('cant', v_cant, 'envio', v_env, 'total', v_cant * (d->>'precio')::numeric + v_env, 'editado', v_ahora, 'editadoPor', uid);
  elsif not lib then
    raise exception 'Solo la librería o el administrador pueden hacer esto.';
  elsif p_accion = 'resolver' then
    select coalesce(jsonb_agg(case when x.a ? 'fin' then x.a else x.a || jsonb_build_object('fin', v_ahora, 'finPor', uid) end order by x.ord), '[]'::jsonb)
      into al from jsonb_array_elements(coalesce(d->'alertas','[]'::jsonb)) with ordinality x(a, ord);
    d := jsonb_set(d, '{alertas}', al);
  elsif p_accion = 'aceptar' then
    if est <> 'ingresado' then raise exception 'Este pedido ya no está por aceptar.'; end if; nuevo := 'aceptado';
    if d->>'origen' = 'web' then d := d || jsonb_build_object('pagoVerificado', true, 'pagoVerificadoPor', uid, 'pagoVerificadoEn', v_ahora); end if;
  elsif p_accion = 'enviar' then
    if est <> 'aceptado' or tipo = 'retiro' then raise exception 'Este pedido no está listo para enviarse.'; end if;
    if coalesce(trim(p_datos->>'guia'),'') = '' then raise exception 'Escribe el número de guía de Servientrega.'; end if;
    d := jsonb_set(d, '{guia}', to_jsonb(trim(p_datos->>'guia'))); nuevo := 'enviado';
    if coalesce(p_datos->>'guiaFoto','') ~ '^guias/[0-9]{4}/[0-9a-f-]{36}\.[a-z0-9]{1,5}$' then d := jsonb_set(d, '{guiaFoto}', to_jsonb(p_datos->>'guiaFoto')); end if;
  elsif p_accion = 'listo' then
    if est <> 'aceptado' or tipo <> 'retiro' then raise exception 'Este pedido no está por alistar.'; end if; nuevo := 'listo';
  elsif p_accion = 'retirado' then
    if est <> 'listo' then raise exception 'Este pedido no está listo para retiro.'; end if; nuevo := 'retirado';
  elsif p_accion = 'cancelar' then
    if est in ('enviado','retirado','cancelado') then raise exception 'Un pedido enviado, retirado o cancelado ya no se cancela.'; end if;
    if coalesce(trim(p_datos->>'motivo'),'') = '' then raise exception 'Escribe el motivo de la cancelación.'; end if;
    d := d || jsonb_build_object('motivo', trim(p_datos->>'motivo')); nuevo := 'cancelado';
  else
    raise exception 'Acción no válida.';
  end if;

  if nuevo is not null then
    d := jsonb_set(d, '{estado}', to_jsonb(nuevo));
    d := jsonb_set(d, array['t', nuevo], to_jsonb(v_ahora));
    d := jsonb_set(d, array['por', nuevo], to_jsonb(uid));
  end if;
  update pedidos set datos = d, act = now() where cod = p_cod;
  return d;
end $$;

-- ===== PEDIDOS QUE LLEGAN DESDE LA WEB (WooCommerce) =====
-- Solo la puede ejecutar la Edge Function "pedido-web" (service_role). Es idempotente por número de pedido web.
create unique index if not exists pedidos_wc_unico on public.pedidos ((datos->>'wcId')) where datos->>'wcId' is not null;

create or replace function public.crear_pedido_web(p_datos jsonb) returns jsonb
language plpgsql security definer set search_path = public as $$
declare
  v_wc text := p_datos->>'wcId'; v_tipo text := coalesce(p_datos->>'tipo','quito'); v_cant int; v_envio numeric; v_total numeric;
  v_cod text; v_ahora text := ahora_iso(); d jsonb; ex jsonb;
begin
  if coalesce(v_wc,'') = '' then raise exception 'Falta el número de pedido web.'; end if;
  select datos into ex from pedidos where datos->>'wcId' = v_wc;
  if ex is not null then return ex; end if;
  if v_tipo not in ('retiro','quito','provincia') then v_tipo := 'quito'; end if;
  v_cant := greatest(coalesce((p_datos->>'cant')::int,1),1);
  v_envio := coalesce((p_datos->>'envio')::numeric,0);
  v_total := coalesce((p_datos->>'total')::numeric, 0);
  v_cod := case v_tipo when 'retiro' then 'RET' when 'quito' then 'UIO' else 'PRV' end
           || '-' || to_char(now() at time zone 'America/Guayaquil', 'DDMM') || '-' || lpad(nextval('pedidos_seq')::text, 3, '0');
  d := jsonb_build_object(
    'cod', v_cod, 'tipo', v_tipo, 'estado', 'ingresado', 'origen', 'web', 'pagoVerificado', false, 'wcId', v_wc,
    'nombre', coalesce(nullif(trim(p_datos->>'nombre'),''),'(sin nombre)'), 'tel', coalesce(nullif(trim(p_datos->>'tel'),''),'(sin teléfono)'),
    'email', coalesce(p_datos->>'email',''), 'cant', v_cant,
    'nombres', coalesce(p_datos->>'nombres',''), 'apellidos', coalesce(p_datos->>'apellidos',''), 'cedula', coalesce(p_datos->>'cedula',''),
    'precio', coalesce((p_datos->>'precio')::numeric, 0), 'envio', v_envio, 'total', v_total,
    'metodo', coalesce(nullif(p_datos->>'metodo',''),'Transferencia'), 'comp', coalesce(p_datos->>'comp',''), 'foto', p_datos->'foto', 'fotoUrl', coalesce(p_datos->>'fotoUrl',''),
    'obs', coalesce(p_datos->>'obs',''), 'dest', coalesce(p_datos->'dest','{}'::jsonb), 'revisar', coalesce((p_datos->>'revisar')::boolean,true),
    'guia', '', 'alertas', '[]'::jsonb, 't', jsonb_build_object('ingresado', v_ahora), 'por', '{}'::jsonb);
  insert into pedidos (cod, datos) values (v_cod, d);
  return d;
end $$;
revoke execute on function public.crear_pedido_web(jsonb) from public, anon, authenticated;
grant execute on function public.crear_pedido_web(jsonb) to service_role;

revoke execute on function public.crear_pedido(jsonb), public.accion_pedido(text, text, jsonb) from public, anon;
grant execute on function public.crear_pedido(jsonb), public.accion_pedido(text, text, jsonb), public.mi_rol() to authenticated;

-- La primera cuenta creada queda como ADMIN activa; las demás esperan aprobación.
create or replace function public.nuevo_usuario() returns trigger
language plpgsql security definer set search_path = public as $$
declare primero boolean := not exists (select 1 from perfiles);
begin
  insert into perfiles (id, nombre, email, rol, activo)
  values (new.id, coalesce(nullif(new.raw_user_meta_data->>'nombre',''), split_part(new.email,'@',1)), new.email,
          case when primero then 'ADMIN' else 'VENTAS' end, primero);
  return new;
end $$;
drop trigger if exists al_crear_usuario on auth.users;
create trigger al_crear_usuario after insert on auth.users for each row execute function public.nuevo_usuario();

alter table public.perfiles enable row level security;
alter table public.pedidos enable row level security;
alter table public.config enable row level security;
revoke all on public.perfiles, public.pedidos, public.config from anon;
revoke insert, update, delete on public.pedidos from authenticated;
revoke insert, delete on public.perfiles, public.config from authenticated;
grant select on public.perfiles, public.pedidos, public.config to authenticated;
grant update (rol, activo, nombre) on public.perfiles to authenticated;
grant update (precio) on public.config to authenticated;

drop policy if exists perfiles_leer on public.perfiles;
create policy perfiles_leer on public.perfiles for select to authenticated using (id = auth.uid() or public.mi_rol() is not null);
drop policy if exists perfiles_admin on public.perfiles;
create policy perfiles_admin on public.perfiles for update to authenticated using (public.mi_rol() = 'ADMIN' and id <> auth.uid()) with check (true);
drop policy if exists pedidos_leer on public.pedidos;
create policy pedidos_leer on public.pedidos for select to authenticated using (public.mi_rol() is not null);
drop policy if exists config_leer on public.config;
create policy config_leer on public.config for select to authenticated using (public.mi_rol() is not null);
drop policy if exists config_admin on public.config;
create policy config_admin on public.config for update to authenticated using (public.mi_rol() = 'ADMIN') with check (public.mi_rol() = 'ADMIN');

insert into storage.buckets (id, name, public) values ('comprobantes', 'comprobantes', false) on conflict (id) do nothing;
drop policy if exists comprobantes_leer on storage.objects;
create policy comprobantes_leer on storage.objects for select to authenticated using (bucket_id = 'comprobantes' and public.mi_rol() is not null);
drop policy if exists comprobantes_subir on storage.objects;
create policy comprobantes_subir on storage.objects for insert to authenticated with check (bucket_id = 'comprobantes' and public.mi_rol() is not null);

do $$
declare t text;
begin
  foreach t in array array['pedidos','perfiles','config'] loop
    begin execute format('alter publication supabase_realtime add table public.%I', t);
    exception when others then null; end;
  end loop;
end $$;
