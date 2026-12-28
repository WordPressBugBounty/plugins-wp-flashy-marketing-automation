<?php

$flashy_cart_data = null;
$flashy_cart_has_items = false;

function flashy_save_cookie($key, $data, $time = true)
{
    $data = base64_encode(json_encode($data));

    if( $time == true )
        $days = time() + 3600 * 24 * 365;
    else
        $days = time() - 10;

    setcookie($key, $data, $days, "/");
}

function flashy_cart_manager()
{
    ?>
        <script>
            function getFlashyCookie(cname) {
                var name = cname + "=";
                var decodedCookie = decodeURIComponent(document.cookie);
                var ca = decodedCookie.split(';');
                for(var i = 0; i <ca.length; i++) {
                    var c = ca[i];
                    while (c.charAt(0) == ' ') {
                        c = c.substring(1);
                    }
                    if (c.indexOf(name) == 0) {
                        return c.substring(name.length, c.length);
                    }
                }
                return "";
            }

            function setFlashyCookie(cname, cvalue) {
                var d = new Date();
                // An empty value removes the cookie.
                d.setTime(d.getTime() + (cvalue ? 365*24*60*60*1000 : -1000));
                var expires = "expires="+ d.toUTCString();
                document.cookie = cname + "=" + cvalue + ";" + expires + ";path=/";
            }

            window.addEventListener('onFlashy', function() {

                // Decoded cookie value, or "" when the cookie is missing or unreadable.
                // This runs on every store page, every 1.2s: it must never throw.
                function readFlashyCartCookie(cname) {
                    try {
                        return window.atob(getFlashyCookie(cname));
                    } catch (e) {
                        return "";
                    }
                }

                function flashyCartManager() {
                    var flashyCache = readFlashyCartCookie("flashy_cache");

                    // The flashy_cart cookie only exists while the cart has items.
                    var flashyCart = readFlashyCartCookie("flashy_cart");

                    if (flashyCache != flashyCart)
                    {
                        setFlashyCookie("flashy_cache", window.btoa(flashyCart));

                        if (!flashyCart)
                            return;

                        try {
                            flashyCart = JSON.parse(flashyCart);
                        } catch (e) {
                            return;
                        }

                        if( flashyCart && flashyCart.value && flashyCart.value > 0 )
                            flashy('UpdateCart', flashyCart);

                        console.log("Flashy Update Cart:", flashyCart);
                    }
                };

                flashyCartManager();

                window.setInterval(function() {
                    flashyCartManager();
                }, 1200);


            });
        </script>
    <?php
}
add_action('wp_footer', "flashy_cart_manager");

function flashy_cart_updated()
{
    global $woocommerce;
    global $flashy_cart_data, $flashy_cart_has_items;

    $items = $woocommerce->cart->get_cart();

    $data = [];

    if( is_callable(array($woocommerce->cart, "get_cart_contents_total")) )
    {
        $calculate_total = false;

        $data['value'] = $woocommerce->cart->get_cart_contents_total();
    }
    else
    {
        $calculate_total = true;

        $data['value'] = 0;
    }

	$child_bundles = [];

    foreach ($items as $item)
    {
        if( isset($item['line_subtotal']) )
        {
            if( $calculate_total )
                $data['value'] += $item['line_subtotal'];

			$product_obj = wc_get_product($item['product_id']);

            if( !$product_obj )
                continue;

			if( $product_obj->get_type() === "bundle" )
			{
				$product_bundle = new WC_Product_Bundle( $item['product_id'] );

				if( $product_bundle )
				{
					$child_items = $product_bundle->get_bundled_items();

					foreach($child_items as $bundle_child)
					{
						$prd_data = $bundle_child->get_data();

						$_product = wc_get_product( $prd_data['product_id'] );

						if( $_product->get_type() == "variable" )
						{
							if( !empty($_product->get_available_variations()) )
							{
								$product_vars = $_product->get_available_variations();

								foreach( $product_vars as $variable )
								{
									$child_bundles[] = $variable['variation_id'];
								}

							}
						}

						$child_bundles[] = $bundle_child->get_data()['product_id'];
					}
				}

				$data['content_ids'][] = $item['product_id'];
			}

			if( $item['variation_id'] == 0 )
            {
                $data['content_ids'][] = $item['product_id'];
            }
            else
            {
                $data['content_ids'][] = $item['variation_id'];
            }
        }
    }

	if( !empty($child_bundles) )
	{
		foreach($data['content_ids'] as $key_id => $bundled)
		{
			if( in_array( $bundled, $child_bundles ) )
			{
				unset($data['content_ids'][$key_id]);
			}
		}

		$data['content_ids'] = array_values(array_unique($data['content_ids']));
	}

    $data['currency'] = get_woocommerce_currency();

    $flashy_cart_data = $data;
    $flashy_cart_has_items = count($items) > 0;

    // Sync the cookie right away. WooCommerce fires this hook while it persists the cart
    // session, before any output, which is the only reliable moment on AJAX requests
    // (?wc-ajax=add_to_cart, theme/plugin ajax add-to-cart, admin-ajax cart updates): by the
    // time 'shutdown' runs the JSON body is already flushed and setcookie() is a no-op.
    flashy_set_cart_cookie();

     if( flashy()->getContactId() && count($items) > 0 )
     {
         flashy()->saveContactCart(flashy()->getContactId(), $items);
     }
}
add_action('woocommerce_cart_updated', "flashy_cart_updated", 10, 2);

/**
 * Keep the flashy_cart cookie in sync with the cart.
 *
 * The cookie only exists while the cart has items, and a Set-Cookie header is only sent
 * when the browser's copy is out of date. A visitor with an empty cart and no cookie gets
 * no header at all: WooCommerce recalculates an empty cart on every page view, so sending
 * the cookie unconditionally put a Set-Cookie on every anonymous page, and page caches
 * (nginx, Varnish, LiteSpeed, CDNs) refuse to store a response that sets a cookie.
 *
 * Can run several times per request.
 */
function flashy_set_cart_cookie()
{
    global $flashy_cart_data, $flashy_cart_has_items;
    static $browser_value = false;

    if ($flashy_cart_data === null || headers_sent())
        return;

    // What the browser holds: what it sent us, then whatever we sent back during this request.
    if ($browser_value === false)
        $browser_value = empty($_COOKIE['flashy_cart']) ? null : wp_unslash($_COOKIE['flashy_cart']);

    $value = $flashy_cart_has_items ? base64_encode(json_encode($flashy_cart_data)) : null;

    if ($value === $browser_value)
        return;

    $browser_value = $value;

    if ($value === null)
    {
        flashy_log("Flashy cart cookie removed: cart is empty");

        setcookie("flashy_cart", "", time() - 3600, "/");

        // flashy_cache is the footer script's copy of the last cart it reported. Removing both
        // together keeps them consistent for pages still running an older, cached copy of that
        // script, which cannot handle a missing flashy_cart next to a filled flashy_cache.
        if (isset($_COOKIE['flashy_cache']))
            setcookie("flashy_cache", "", time() - 3600, "/");

        return;
    }

    flashy_log("Flashy cart cookie set: " . json_encode($flashy_cart_data));
    flashy_save_cookie("flashy_cart", $flashy_cart_data);
}

// Fallbacks: flashy_cart_updated() already syncs the cookie as soon as the cart changes.
add_action('wp_footer', 'flashy_set_cart_cookie', 9999);
add_action('shutdown', 'flashy_set_cart_cookie', 0);

/**
 * Set cookie for WooCommerce Store API (REST) requests.
 * The Store API uses wp-json/wc/store/v1/cart/* endpoints.
 */
function flashy_set_cart_cookie_rest_response($response, $server, $request)
{
    $route = $request->get_route();

    // Only handle WooCommerce Store API cart routes
    if (strpos($route, '/wc/store') !== false && strpos($route, '/cart') !== false) {
        flashy_set_cart_cookie();
    }

    return $response;
}
add_filter('rest_post_dispatch', 'flashy_set_cart_cookie_rest_response', 9999, 3);

add_action( 'wp_footer', 'flashy_product_ajax_add_to_cart_js_script' );
function flashy_product_ajax_add_to_cart_js_script() {
    ?>
    <script>
        window.FlashyAddToCart = function FlashyAddToCart(products_id, popup_id = null, callback = null) {
            if( products_id && products_id.toString().length > 0 ) {
                jQuery.ajax({
                    type: 'POST',
                    url: wc_add_to_cart_params.wc_ajax_url.toString().replace('%%endpoint%%', 'flashy_function_add_to_cart'),
                    data: {
                        products_id,
                    },
                    success: function (response) {
                        jQuery(document.body).trigger("wc_fragment_refresh");

                        if( callback !== null )
			                callback();
                    },
                    error: function (error) {
                        console.log(error);
                    }
                });
            }
        }
    </script>
    <?php
}

add_action( 'wc_ajax_flashy_function_add_to_cart', 'flashy_function_add_to_cart_handler' );
add_action( 'wc_ajax_nopriv_flashy_function_add_to_cart', 'flashy_function_add_to_cart_handler' );

function flashy_function_add_to_cart_handler() {

    if( isset($_POST['products_id']) )
    {
        $products = [];

        if( strpos($_POST['products_id'], ',') !== false )
        {
            $products = explode(',', $_POST['products_id']);
        }
        else
        {
            $products[] = $_POST['products_id'];
        }

        foreach( $products as $product_id )
        {
            $product = wc_get_product( $product_id );

            if( !$product )
                return wp_send_json(["success" => false, "error" => "Product not found."]);

            //variation product else product
            if( wp_get_post_parent_id($product->get_id()) != 0 )
            {
                $variation_id = $product_id;
                $product_id = wp_get_post_parent_id($product->get_id());
                $variation = $product->get_variation_attributes();
            }
            else
            {
                $variation_id = 0;
                $variation = [];
            }

            // Add to cart
            $cart_item_key = WC()->cart->add_to_cart( $product_id, 1, $variation_id, $variation, [] );
        }

        if(!$cart_item_key) wp_send_json(["success" => false, "error" => "Something went wrong."]);

        wp_send_json(["success" => true, "token" => $cart_item_key]);
        wp_die();
    }
}

