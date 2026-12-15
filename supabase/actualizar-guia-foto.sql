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
