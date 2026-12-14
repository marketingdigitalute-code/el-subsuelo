if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * Crónica EL SUBSUELO — Campos del checkout (bloques) para Servientrega y la plataforma de pedidos.
 * - Cédula (obligatoria), referencia de ubicación (obligatoria en envíos), calle secundaria (opcional).
 * - Comprobante de pago (obligatorio): lo sube a Google Drive con el flujo ya existente y guarda la URL en el pedido.
 * - Oculta el código postal (Servientrega no lo usa).
 * Todo queda en meta del pedido para que el webhook lo lleve a la plataforma.
 */

/* ---- 1. Campos adicionales del checkout por bloques ---- */
add_action( 'woocommerce_init', function () {
	if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) { return; }

	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/cedula',
		'label'    => 'Cédula o RUC de quien recibe',
		'location' => 'address',
		'type'     => 'text',
		'required' => true,
		'attributes' => array( 'inputmode' => 'numeric', 'maxlength' => '13', 'autocomplete' => 'off' ),
		'validate_callback' => function ( $value ) {
			$v = preg_replace( '/\D/', '', (string) $value );
			if ( strlen( $v ) !== 10 && strlen( $v ) !== 13 ) {
				return new WP_Error( 'cedula_invalida', 'Escribe una cédula de 10 dígitos o un RUC de 13 dígitos.' );
			}
			return true;
		},
		'sanitize_callback' => function ( $value ) { return preg_replace( '/\D/', '', (string) $value ); },
	) );

	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/calle2',
		'label'    => 'Calle secundaria',
		'location' => 'address',
		'type'     => 'text',
		'required' => false,
	) );

	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/referencia',
		'label'    => 'Referencia de ubicación para Servientrega (edificio, color de casa, punto conocido)',
		'location' => 'address',
		'type'     => 'text',
		'required' => false,
		'validate_callback' => function ( $value ) {
			if ( 'retiro' === subsuelo_entrega_elegida() ) { return true; }
			if ( strlen( trim( (string) $value ) ) < 5 ) {
				return new WP_Error( 'ref_corta', 'Escribe una referencia de ubicación para que Servientrega encuentre la dirección.' );
			}
			return true;
		},
	) );

	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/comprobante_num',
		'label'    => 'Número de comprobante o referencia de la transferencia',
		'location' => 'order',
		'type'     => 'text',
		'required' => false,
		'attributes' => array( 'maxlength' => '40' ),
	) );
	// Campo que recibe la URL del comprobante subido (lo llena el script de abajo). Oculto visualmente.
	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/comprobante_url',
		'label'    => 'Comprobante (se llena al subir el archivo)',
		'location' => 'order',
		'type'     => 'text',
		'required' => false,
		'sanitize_callback' => function ( $value ) { return esc_url_raw( (string) $value ); },
	) );
} );

/* Al menos uno: número de comprobante o archivo. */
add_action( 'woocommerce_store_api_checkout_update_order_from_request', function ( $order, $request ) {
	$num = (string) $order->get_meta( '_wc_other/cronica/comprobante_num' );
	$url = (string) $order->get_meta( '_wc_other/cronica/comprobante_url' );
	if ( '' === trim( $num ) && ! preg_match( '#^https://#', $url ) ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'sin_comprobante', 'Escribe el número de comprobante o sube la foto de la transferencia.', 400 );
	}
}, 10, 2 );

/* Retiro en el local: la referencia no aplica. Se valida en servidor según el método de envío elegido. */
add_action( 'woocommerce_blocks_validate_location_address_fields', function ( $errors, $fields, $group ) {
	if ( 'retiro' === subsuelo_entrega_elegida() && is_wp_error( $errors ) ) { $errors->remove( 'ref_corta' ); }
}, 10, 3 );

/* ---- 1b. Entrega: campo "Retiro o envío" + cuota de envío calculada en servidor (Quito $3, resto $7, retiro $0) ---- */
add_action( 'woocommerce_init', function () {
	if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) { return; }
	woocommerce_register_additional_checkout_field( array(
		'id'       => 'cronica/entrega',
		'label'    => '¿Cómo quieres recibir el libro?',
		'location' => 'contact',
		'type'     => 'select',
		'required' => true,
		'options'  => array(
			array( 'value' => 'envio',  'label' => 'Envío por Servientrega a mi dirección (Quito $3,00 · resto del país $7,00)' ),
			array( 'value' => 'retiro', 'label' => 'Retiro en Librería UTE, Quito (sin costo)' ),
		),
	) );
} );

function subsuelo_entrega_elegida() {
	if ( function_exists( 'WC' ) && WC()->session ) {
		$v = (string) WC()->session->get( 'subsuelo_entrega' );
		if ( in_array( $v, array( 'envio', 'retiro' ), true ) ) { return $v; }
	}
	return 'envio';
}
/* Guardar la elección en sesión cada vez que el checkout por bloques actualiza datos */
add_action( 'woocommerce_set_additional_field_value', function ( $key, $value, $group, $wc_object ) {
	if ( 'cronica/entrega' === $key && function_exists( 'WC' ) && WC()->session ) { WC()->session->set( 'subsuelo_entrega', (string) $value ); }
}, 10, 4 );
add_filter( 'woocommerce_get_default_value_for_cronica/entrega', function ( $value, $group, $wc_object ) {
	return $value ? $value : subsuelo_entrega_elegida();
}, 10, 3 );

function subsuelo_costo_envio() {
	if ( 'retiro' === subsuelo_entrega_elegida() ) { return 0; }
	$state = ''; $city = '';
	if ( function_exists( 'WC' ) && WC()->customer ) {
		$state = (string) ( WC()->customer->get_shipping_state() ?: WC()->customer->get_billing_state() );
		$city  = strtolower( remove_accents( (string) ( WC()->customer->get_shipping_city() ?: WC()->customer->get_billing_city() ) ) );
	}
	$es_quito = in_array( $state, array( 'EC-P', '' ), true ) && strpos( $city, 'quito' ) !== false; /* solo la ciudad de Quito paga $3; resto de Pichincha $7 */
	return $es_quito ? 3 : 7;
}
add_action( 'woocommerce_cart_calculate_fees', function ( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) { return; }
	$c = subsuelo_costo_envio();
	if ( $c > 0 ) { $cart->add_fee( 3 === $c ? 'Envío a Quito (Servientrega)' : 'Envío a provincia (Servientrega)', $c, false ); }
}, 30 );

/* ---- 2. Teléfono obligatorio (Servientrega lo exige); código postal: no se pide ---- */
add_filter( 'woocommerce_checkout_phone_option', function () { return 'required'; } );
add_filter( 'pre_option_woocommerce_checkout_phone_field', function () { return 'required'; } );
add_filter( 'woocommerce_get_country_locale', function ( $locale ) {
	$locale['EC']['postcode'] = array( 'required' => false, 'hidden' => true );
	return $locale;
} );
add_filter( 'woocommerce_default_address_fields', function ( $fields ) {
	if ( isset( $fields['postcode'] ) ) { $fields['postcode']['required'] = false; }
	return $fields;
}, 20 );

/* ---- 3. Copiar los campos a las claves que lee la plataforma (webhook) ---- */
add_action( 'woocommerce_store_api_checkout_order_processed', function ( $order ) {
	$ced = (string) $order->get_meta( '_wc_shipping/cronica/cedula' );
	if ( '' === $ced ) { $ced = (string) $order->get_meta( '_wc_billing/cronica/cedula' ); }
	$ref = (string) $order->get_meta( '_wc_shipping/cronica/referencia' );
	if ( '' === $ref ) { $ref = (string) $order->get_meta( '_wc_billing/cronica/referencia' ); }
	$sec = (string) $order->get_meta( '_wc_shipping/cronica/calle2' );
	if ( '' === $sec ) { $sec = (string) $order->get_meta( '_wc_billing/cronica/calle2' ); }
	$url = (string) $order->get_meta( '_wc_other/cronica/comprobante_url' );
	$num = (string) $order->get_meta( '_wc_other/cronica/comprobante_num' );
	if ( $num ) { $order->update_meta_data( 'comprobante_num', $num ); }

	if ( $ced ) { $order->update_meta_data( 'cedula', $ced ); }
	if ( $ref ) { $order->update_meta_data( 'referencia', $ref ); }
	if ( $sec ) { $order->update_meta_data( 'calle_secundaria', $sec ); }
	if ( $url ) { $order->update_meta_data( 'comprobante_url', $url ); }

	$entrega = '';
	foreach ( array( '_wc_additional/cronica/entrega', '_wc_contact/cronica/entrega', '_wc_other/cronica/entrega', '_wc_billing/cronica/entrega', '_wc_shipping/cronica/entrega' ) as $k ) {
		$v = (string) $order->get_meta( $k ); if ( '' !== $v ) { $entrega = $v; break; }
	}
	if ( '' === $entrega ) { $entrega = subsuelo_entrega_elegida(); }
	if ( 'retiro' === $entrega ) { $tipo = 'retiro'; }
	else {
		$st = (string) ( $order->get_shipping_state() ?: $order->get_billing_state() );
		$ci = strtolower( remove_accents( (string) ( $order->get_shipping_city() ?: $order->get_billing_city() ) ) );
		$tipo = ( in_array( $st, array( 'EC-P', '' ), true ) && strpos( $ci, 'quito' ) !== false ) ? 'quito' : 'provincia';
	}
	$order->update_meta_data( 'tipo_entrega', $tipo );
	$order->save();
}, 5 );

/* ---- 4. Subida del comprobante: se guarda en el propio sitio (wp-content/uploads/comprobantes-subsuelo, carpeta privada) ---- */
add_action( 'wp_ajax_subsuelo_subir_comprobante', 'subsuelo_subir_comprobante' );
add_action( 'wp_ajax_nopriv_subsuelo_subir_comprobante', 'subsuelo_subir_comprobante' );
function subsuelo_subir_comprobante() {
	check_ajax_referer( 'subsuelo_comprobante', 'nonce' );
	if ( empty( $_FILES['archivo']['tmp_name'] ) ) { wp_send_json_error( array( 'message' => 'No se recibió el comprobante.' ), 400 ); }
	$f = $_FILES['archivo'];
	if ( ! empty( $f['error'] ) ) { wp_send_json_error( array( 'message' => 'No se pudo leer el archivo.' ), 400 ); }
	if ( (int) $f['size'] > 5 * 1024 * 1024 ) { wp_send_json_error( array( 'message' => 'El comprobante no puede superar 5 MB.' ), 400 ); }
	$chk  = wp_check_filetype_and_ext( $f['tmp_name'], $f['name'] );
	$mime = ! empty( $chk['type'] ) ? $chk['type'] : '';
	$ext  = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf' );
	if ( ! isset( $ext[ $mime ] ) ) { wp_send_json_error( array( 'message' => 'Solo se permiten archivos JPG, PNG, WEBP o PDF.' ), 400 ); }
	$up  = wp_upload_dir();
	$dir = trailingslashit( $up['basedir'] ) . 'comprobantes-subsuelo';
	if ( ! wp_mkdir_p( $dir ) ) { wp_send_json_error( array( 'message' => 'No se pudo preparar la carpeta.' ), 500 ); }
	if ( ! file_exists( $dir . '/index.html' ) ) { file_put_contents( $dir . '/index.html', '' ); }
	$nombre  = 'comp-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 16, false, false ) . '.' . $ext[ $mime ];
	$destino = $dir . '/' . $nombre;
	if ( ! move_uploaded_file( $f['tmp_name'], $destino ) ) { wp_send_json_error( array( 'message' => 'No se pudo guardar el archivo.' ), 500 ); }
	chmod( $destino, 0644 );
	$url = trailingslashit( $up['baseurl'] ) . 'comprobantes-subsuelo/' . $nombre;
	if ( function_exists( 'WC' ) && WC()->session ) { WC()->session->set( 'subsuelo_comprobante_url', $url ); }
	wp_send_json_success( array( 'url' => $url, 'name' => sanitize_file_name( $f['name'] ) ) );
}

/* En el panel del pedido: enlace al comprobante */
add_action( 'woocommerce_admin_order_data_after_billing_address', function ( $order ) {
	$url = $order->get_meta( 'comprobante_url' );
	if ( $url ) { echo '<p><strong>Comprobante de pago:</strong> <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Ver comprobante</a></p>'; }
	$ced = $order->get_meta( 'cedula' ); $ref = $order->get_meta( 'referencia' ); $sec = $order->get_meta( 'calle_secundaria' ); $tipo = $order->get_meta( 'tipo_entrega' );
	if ( $ced || $ref ) { echo '<p>' . ( $ced ? '<strong>Cédula:</strong> ' . esc_html( $ced ) . '<br>' : '' ) . ( $sec ? '<strong>Calle secundaria:</strong> ' . esc_html( $sec ) . '<br>' : '' ) . ( $ref ? '<strong>Referencia:</strong> ' . esc_html( $ref ) . '<br>' : '' ) . ( $tipo ? '<strong>Entrega:</strong> ' . esc_html( $tipo ) : '' ) . '</p>'; }
}, 5 );

add_action( 'wp_footer', function () {
	if ( is_admin() ) { return; }
	$ajax = esc_url( admin_url( 'admin-ajax.php' ) );
	$nonce = wp_create_nonce( 'subsuelo_comprobante' );
	?>
<style>
.cronica-proof{margin:18px 0 6px;padding:18px 20px;border:1px solid #d9cdbd;border-radius:12px;background:#fffaf2;color:#241b16}
.cronica-proof h3{margin:0 0 6px;font-size:20px}.cronica-proof p{margin:0 0 10px;color:#51463e;font-size:14px}
.cronica-proof input[type=file]{display:block;width:100%;padding:10px;border:1px solid #bcae9b;border-radius:7px;background:#fff}
.cronica-proof .st{display:block;margin-top:8px;font-weight:600;font-size:14px}.cronica-proof .ok{color:#24713b}.cronica-proof .bad{color:#a12626}
.cronica-proof img.prev{display:block;max-width:220px;max-height:160px;margin-top:10px;border-radius:8px;border:1px solid #d9cdbd}
.wc-block-components-address-form__postcode{display:none!important}
/* Estrellas de reseñas: la fuente eicons no trae el glifo; se dibuja la estrella con CSS */
.elementor-star-rating i.elementor-star-full::before,.elementor-star-rating i.elementor-star-empty::before,.elementor-star-rating i.elementor-star-half::before{content:"\2605"!important;font-family:Arial,"Segoe UI Symbol","Apple Symbols",sans-serif!important;font-style:normal;font-weight:400}
.elementor-star-rating i.elementor-star-empty::before{color:#d9d4c6}
.wc-block-components-address-form__cronica-comprobante_url{position:absolute!important;left:-9999px!important;width:1px!important;height:1px!important;overflow:hidden!important}
</style>
<script>
(function(){
  var AJAX=<?php echo wp_json_encode( $ajax ); ?>, NONCE=<?php echo wp_json_encode( $nonce ); ?>;
  function hiddenInput(){ return document.querySelector('input[id$="cronica-comprobante_url"]'); }
  function setHidden(v){ var h=hiddenInput(); if(!h) return; var setter=Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype,'value').set; setter.call(h,v); h.dispatchEvent(new Event('input',{bubbles:true})); h.dispatchEvent(new Event('change',{bubbles:true})); h.dispatchEvent(new Event('blur',{bubbles:true})); }
  function build(){
    var h=hiddenInput(); if(!h || document.getElementById('cronica-proof-box')) return;
    var numInp=document.querySelector('input[id$="cronica-comprobante_num"]');
    var wrap=(numInp&&(numInp.closest('.wc-block-components-text-input')||numInp.parentElement))||h.closest('.wc-block-components-text-input')||h.parentElement;
    var box=document.createElement('div'); box.className='cronica-proof'; box.id='cronica-proof-box';
    box.innerHTML='<h3>Comprobante de pago</h3><p>Transfiere a la cuenta de Librería UTE (Banco Pichincha, ahorros 2216258624, RUC 1792928702001). Escribe el número de comprobante en el campo de abajo o sube aquí la foto o PDF; basta con uno de los dos.</p><input type="file" id="cronica-proof-file" accept="image/jpeg,image/png,image/webp,application/pdf"><span class="st" id="cronica-proof-st"></span>';
    wrap.parentElement.insertBefore(box, wrap);
    var inp=box.querySelector('#cronica-proof-file'), st=box.querySelector('#cronica-proof-st');
    inp.addEventListener('change',function(){
      var f=inp.files&&inp.files[0]; setHidden(''); var old=box.querySelector('img.prev'); if(old) old.remove(); if(!f) return;
      if(f.size>5*1024*1024){ inp.value=''; st.className='st bad'; st.textContent='El comprobante no puede superar 5 MB.'; return; }
      var fd=new FormData(); fd.append('action','subsuelo_subir_comprobante'); fd.append('nonce',NONCE); fd.append('archivo',f,f.name);
      inp.disabled=true; st.className='st ok'; st.textContent='Guardando comprobante…';
      fetch(AJAX,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){return r.json();}).then(function(r){
        if(!r||!r.success||!r.data||!r.data.url) throw new Error(r&&r.data&&r.data.message?r.data.message:'No se pudo guardar el comprobante.');
        setHidden(r.data.url); st.className='st ok'; st.textContent='Comprobante guardado: '+(r.data.name||f.name);
        if(/^image\//.test(f.type)){ var im=document.createElement('img'); im.className='prev'; im.alt='Vista previa'; im.src=URL.createObjectURL(f); box.appendChild(im); }
      }).catch(function(e){ inp.value=''; st.className='st bad'; st.textContent=e.message||'No se pudo guardar el comprobante.'; }).finally(function(){ inp.disabled=false; });
    });
  }
  var t=setInterval(build,600); setTimeout(function(){clearInterval(t)},60000);
  document.addEventListener('DOMContentLoaded',build);
})();
</script>
	<?php
}, 30 );
