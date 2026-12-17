<?php
/**
 * WooCommerce Discord Notifications
 * Sends configurable Discord webhook embeds for order status changes,
 * new customers, low/out-of-stock alerts, and new product reviews.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// -----------------------------------------------------------------------------
// 1. REGISTER SETTINGS, SCHEMAS & DEFAULTS
// -----------------------------------------------------------------------------
add_action( 'admin_menu', 'cwdn_add_admin_menu', 99 );
function cwdn_add_admin_menu() {
    add_submenu_page(
        'woocommerce',
        'Discord Notifications',
        'Discord Notifications',
        'manage_woocommerce',
        'cwdn-settings',
        'cwdn_render_settings_page'
    );
}

add_filter( 'option_page_capability_cwdn_settings_group', 'cwdn_settings_capability' );
function cwdn_settings_capability() {
    return 'manage_woocommerce';
}

add_action( 'admin_init', 'cwdn_register_settings' );
function cwdn_register_settings() {
    register_setting(
        'cwdn_settings_group',
        'cwdn_config',
        [ 'sanitize_callback' => 'cwdn_sanitize_settings' ]
    );
}

function cwdn_get_schemas() {
    $order_schema = [
        'name'  => 'Name',
        'email' => 'Email',
        'ip'    => 'IP Address',
        'total' => 'Total',
        'items' => 'Items',
    ];

    return [
        'completed'    => $order_schema,
        'pending'      => $order_schema,
        'on-hold'      => $order_schema,
        'processing'   => $order_schema,
        'failed'       => $order_schema,
        'refunded'     => $order_schema,
        'cancelled'    => $order_schema,
        'new_customer' => [
            'name'  => 'Name',
            'email' => 'Email',
            'ip'    => 'IP Address',
        ],
        'low_stock'    => [],
        'new_review'   => [
            'name'       => 'Name',
            'email'      => 'Email',
            'ip'         => 'IP Address',
            'hide_title' => 'Hide Title if Empty',
        ],
    ];
}

function cwdn_get_defaults() {
    $defaults = [ 'min_order' => '1', 'notifs' => [] ];

    $order_defaults = [
        'enable'  => '0',
        'url'     => '',
        'mention' => '',
        'color'   => '#5cb85c',
        'data'    => [ 'name' => '1', 'total' => '1', 'items' => '1' ],
    ];

    $statuses = [ 'completed', 'pending', 'on-hold', 'processing', 'failed', 'refunded', 'cancelled' ];
    foreach ( $statuses as $s ) {
        $defaults['notifs'][ $s ] = $order_defaults;
    }

    $defaults['notifs']['pending']['color']    = '#f0ad4e';
    $defaults['notifs']['on-hold']['color']    = '#f0ad4e';
    $defaults['notifs']['processing']['color'] = '#9b59b6';
    $defaults['notifs']['failed']['color']     = '#d9534f';
    $defaults['notifs']['refunded']['color']   = '#7f8c8d';
    $defaults['notifs']['cancelled']['color']  = '#d9534f';

    $defaults['notifs']['new_customer'] = [
        'enable'  => '0',
        'url'     => '',
        'mention' => '',
        'color'   => '#3498db',
        'data'    => [ 'name' => '1' ],
    ];
    $defaults['notifs']['low_stock'] = [
        'enable'  => '0',
        'url'     => '',
        'mention' => '',
        'color'   => '#f1c40f',
        'data'    => [],
    ];
    $defaults['notifs']['new_review'] = [
        'enable'  => '0',
        'url'     => '',
        'mention' => '',
        'color'   => '#2ecc71',
        'data'    => [ 'name' => '1', 'hide_title' => '1' ],
    ];

    return $defaults;
}

function cwdn_sanitize_mention( $raw ) {
    // Preserve Discord mentions like <@&123456789> or <@123456789> that sanitize_text_field() would strip
    $clean = preg_replace( '/[\x00-\x1F\x7F]+/', '', trim( (string) $raw ) );
    return mb_substr( $clean, 0, 100 );
}

function cwdn_sanitize_settings( $input ) {
    $input    = is_array( $input ) ? $input : [];
    $defaults = cwdn_get_defaults();
    $schemas  = cwdn_get_schemas();

    $min_order = ( isset( $input['min_order'] ) && is_numeric( $input['min_order'] ) )
        ? (string) max( 0, (float) $input['min_order'] )
        : '0';

    $clean = [
        'min_order' => $min_order,
        'notifs'    => [],
    ];

    $raw_notifs = ( isset( $input['notifs'] ) && is_array( $input['notifs'] ) ) ? $input['notifs'] : [];

    foreach ( $defaults['notifs'] as $key => $default_row ) {
        $row = ( isset( $raw_notifs[ $key ] ) && is_array( $raw_notifs[ $key ] ) ) ? $raw_notifs[ $key ] : [];

        $raw_url = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
        if ( $raw_url !== '' && ! wp_http_validate_url( $raw_url ) ) {
            add_settings_error(
                'cwdn_config',
                'invalid_url_' . $key,
                sprintf( 'Webhook URL for "%s" is not a valid URL and was cleared.', $key ),
                'error'
            );
            $safe_url = '';
        } else {
            $safe_url = esc_url_raw( $raw_url );
        }

        $color = isset( $row['color'] ) ? sanitize_hex_color( (string) $row['color'] ) : '';
        if ( empty( $color ) ) {
            $color = $default_row['color'];
        }

        $allowed_data = isset( $schemas[ $key ] ) ? array_keys( $schemas[ $key ] ) : [];
        $clean_data   = [];
        if ( ! empty( $row['data'] ) && is_array( $row['data'] ) ) {
            foreach ( $allowed_data as $data_key ) {
                if ( ! empty( $row['data'][ $data_key ] ) ) {
                    $clean_data[ $data_key ] = '1';
                }
            }
        }

        $clean['notifs'][ $key ] = [
            'enable'  => ! empty( $row['enable'] ) ? '1' : '0',
            'url'     => $safe_url,
            'mention' => isset( $row['mention'] ) ? cwdn_sanitize_mention( $row['mention'] ) : '',
            'color'   => $color,
            'data'    => $clean_data,
        ];
    }

    return $clean;
}

function cwdn_get_options() {
    $defaults = cwdn_get_defaults();
    $saved    = get_option( 'cwdn_config', [] );
    if ( ! is_array( $saved ) ) {
        $saved = [];
    }

    $options = wp_parse_args( $saved, $defaults );
    if ( ! isset( $options['notifs'] ) || ! is_array( $options['notifs'] ) ) {
        $options['notifs'] = $defaults['notifs'];
    }

    foreach ( $defaults['notifs'] as $k => $v ) {
        if ( isset( $saved['notifs'][ $k ] ) && is_array( $saved['notifs'][ $k ] ) ) {
            $options['notifs'][ $k ]           = wp_parse_args( $saved['notifs'][ $k ], $v );
            $options['notifs'][ $k ]['enable'] = ! empty( $saved['notifs'][ $k ]['enable'] ) ? '1' : '0';
            $options['notifs'][ $k ]['data']   = ( isset( $saved['notifs'][ $k ]['data'] ) && is_array( $saved['notifs'][ $k ]['data'] ) )
                ? $saved['notifs'][ $k ]['data']
                : [];
        } else {
            $options['notifs'][ $k ] = $v;
        }
    }

    return $options;
}

// -----------------------------------------------------------------------------
// 2. RENDER ADMIN UI
// -----------------------------------------------------------------------------
function cwdn_render_settings_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html__( 'You do not have permission to access this page.' ) );
    }

    $options = cwdn_get_options();
    $notifs  = $options['notifs'];
    $schemas = cwdn_get_schemas();

    $render_row = function ( $key, $label ) use ( $notifs, $schemas ) {
        $data    = $notifs[ $key ];
        $schema  = $schemas[ $key ] ?? [];
        $checked = ! empty( $data['enable'] ) ? 'checked' : '';
        $ekey    = esc_attr( $key );

        echo '<tr>';
        echo '<td><strong>' . esc_html( $label ) . '</strong></td>';
        echo '<td><input type="checkbox" name="cwdn_config[notifs][' . $ekey . '][enable]" value="1" ' . $checked . '></td>';

        echo '<td>';
        echo '<div style="display: flex; gap: 4px; align-items: center;">';
        echo '<input type="password" id="url_' . $ekey . '" name="cwdn_config[notifs][' . $ekey . '][url]" value="' . esc_attr( $data['url'] ) . '" autocomplete="new-password" placeholder="https://discord.com/api/webhooks/..." style="width: 100%;">';
        echo '<button type="button" class="button button-secondary" onclick="var x = document.getElementById(\'url_' . $ekey . '\'); x.type = (x.type === \'password\' ? \'text\' : \'password\');" title="Show/Hide URL">👁️</button>';
        echo '</div>';
        echo '</td>';

        echo '<td><input type="text" name="cwdn_config[notifs][' . $ekey . '][mention]" value="' . esc_attr( $data['mention'] ) . '" style="width: 100%;" placeholder="@here or <@&role>"></td>';
        echo '<td><input type="color" name="cwdn_config[notifs][' . $ekey . '][color]" value="' . esc_attr( $data['color'] ) . '"></td>';

        echo '<td style="font-size: 11px;">';
        foreach ( $schema as $data_key => $friendly_name ) {
            $chk = ! empty( $data['data'][ $data_key ] ) ? 'checked' : '';
            echo '<label style="display:block; margin-bottom: 2px;"><input type="checkbox" name="cwdn_config[notifs][' . $ekey . '][data][' . esc_attr( $data_key ) . ']" value="1" ' . $chk . '> ' . esc_html( $friendly_name ) . '</label>';
        }
        echo '</td>';
        echo '</tr>';
    };
    ?>
    <div class="wrap">
        <h1>Discord Notifications Configuration</h1>
        <?php settings_errors(); ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'cwdn_settings_group' ); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="cwdn_min_order">Minimum Order Value</label></th>
                    <td>
                        <input type="number" id="cwdn_min_order" name="cwdn_config[min_order]" value="<?php echo esc_attr( $options['min_order'] ); ?>" min="0" step="0.01" style="width: 90px;">
                        <span class="description">Only notify for orders of at least this amount. Set to 0 for all.</span>
                    </td>
                </tr>
            </table>

            <h3>Order Notifications</h3>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width: 110px;">Status</th>
                        <th style="width: 55px;">Enable</th>
                        <th>Webhook URL</th>
                        <th style="width: 140px;">Mention</th>
                        <th style="width: 60px;">Color</th>
                        <th style="width: 170px;">Data to Include</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $render_row( 'completed', 'Completed' );
                    $render_row( 'pending', 'Pending' );
                    $render_row( 'on-hold', 'On Hold' );
                    $render_row( 'processing', 'Processing' );
                    $render_row( 'failed', 'Failed' );
                    $render_row( 'refunded', 'Refunded' );
                    $render_row( 'cancelled', 'Cancelled' );
                    ?>
                </tbody>
            </table>

            <h3>Special Notifications</h3>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width: 110px;">Event</th>
                        <th style="width: 55px;">Enable</th>
                        <th>Webhook URL</th>
                        <th style="width: 140px;">Mention</th>
                        <th style="width: 60px;">Color</th>
                        <th style="width: 170px;">Data to Include</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $render_row( 'new_customer', 'New Customer' );
                    $render_row( 'low_stock', 'Low / Out of Stock' );
                    $render_row( 'new_review', 'New Product Review' );
                    ?>
                </tbody>
            </table>

            <?php submit_button( 'Save Settings' ); ?>
        </form>
    </div>
    <?php
}

// -----------------------------------------------------------------------------
// 3. EVENT DISPATCHER CORE
// -----------------------------------------------------------------------------
function cwdn_decode_text( $text ) {
    return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
}

function cwdn_truncate( $text, $max_len ) {
    $text = (string) $text;
    if ( mb_strlen( $text, 'UTF-8' ) <= $max_len ) {
        return $text;
    }
    return mb_substr( $text, 0, $max_len - 1, 'UTF-8' ) . '…';
}

function cwdn_is_event_enabled( $event_key ) {
    $options = cwdn_get_options();
    $config  = $options['notifs'][ $event_key ] ?? null;
    return ( $config && ! empty( $config['enable'] ) && ! empty( $config['url'] ) );
}

function cwdn_dispatch_discord_webhook( $event_key, $message_content, $embed_data ) {
    $options = cwdn_get_options();
    $config  = $options['notifs'][ $event_key ] ?? null;

    if ( ! $config || empty( $config['enable'] ) || empty( $config['url'] ) || ! wp_http_validate_url( $config['url'] ) ) {
        return;
    }

    $hex       = sanitize_hex_color( $config['color'] ) ?: '#5865F2';
    $color_dec = hexdec( ltrim( $hex, '#' ) );

    // Enforce Discord embed constraints so empty/oversized values never trigger HTTP 400
    if ( isset( $embed_data['title'] ) ) {
        $title = trim( (string) $embed_data['title'] );
        if ( $title === '' ) {
            unset( $embed_data['title'] );
        } else {
            $embed_data['title'] = cwdn_truncate( $title, 256 );
        }
    }

    if ( isset( $embed_data['description'] ) ) {
        $desc = trim( (string) $embed_data['description'] );
        if ( $desc === '' ) {
            unset( $embed_data['description'] );
        } else {
            $embed_data['description'] = cwdn_truncate( $desc, 4096 );
        }
    }

    if ( ! empty( $embed_data['fields'] ) && is_array( $embed_data['fields'] ) ) {
        $safe_fields = [];
        foreach ( array_slice( $embed_data['fields'], 0, 25 ) as $field ) {
            $fname = trim( (string) ( $field['name'] ?? '' ) );
            $fval  = trim( (string) ( $field['value'] ?? '' ) );
            if ( $fname === '' ) {
                continue;
            }
            $safe_fields[] = [
                'name'   => cwdn_truncate( $fname, 256 ),
                'value'  => cwdn_truncate( $fval !== '' ? $fval : 'N/A', 1024 ),
                'inline' => ! empty( $field['inline'] ),
            ];
        }
        $embed_data['fields'] = $safe_fields;
    }

    if ( isset( $embed_data['url'] ) && ! wp_http_validate_url( $embed_data['url'] ) ) {
        unset( $embed_data['url'] );
    }

    $embed_data['color']     = $color_dec;
    $embed_data['timestamp'] = gmdate( 'c' );

    $content = trim( ( ! empty( $config['mention'] ) ? $config['mention'] . ' ' : '' ) . trim( (string) $message_content ) );

    $payload = [ 'embeds' => [ $embed_data ] ];
    if ( $content !== '' ) {
        $payload['content'] = cwdn_truncate( $content, 2000 );
    }

    $response = wp_remote_post( $config['url'], [
        'timeout' => 5,
        'headers' => [ 'Content-Type' => 'application/json' ],
        'body'    => wp_json_encode( $payload ),
    ] );

    if ( function_exists( 'wc_get_logger' ) ) {
        if ( is_wp_error( $response ) ) {
            wc_get_logger()->error(
                sprintf( '[%s] Discord webhook failed: %s', $event_key, $response->get_error_message() ),
                [ 'source' => 'cw-discord-notifications' ]
            );
        } else {
            $code = (int) wp_remote_retrieve_response_code( $response );
            if ( $code < 200 || $code >= 300 ) {
                wc_get_logger()->error(
                    sprintf( '[%s] Discord webhook returned HTTP %d: %s', $event_key, $code, wp_remote_retrieve_body( $response ) ),
                    [ 'source' => 'cw-discord-notifications' ]
                );
            }
        }
    }
}

// -----------------------------------------------------------------------------
// 4. WOOCOMMERCE ORDER HOOK
// -----------------------------------------------------------------------------
add_action( 'woocommerce_order_status_changed', 'cwdn_handle_order_status_change', 10, 4 );
function cwdn_handle_order_status_change( $order_id, $old_status, $new_status, $order = null ) {
    $new_status = str_replace( 'wc-', '', (string) $new_status );

    if ( ! cwdn_is_event_enabled( $new_status ) ) {
        return;
    }

    if ( ! ( $order instanceof WC_Order ) ) {
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
    }
    if ( ! ( $order instanceof WC_Order ) ) {
        return;
    }

    $options = cwdn_get_options();
    if ( (float) $order->get_total() < (float) $options['min_order'] ) {
        return;
    }

    $data_prefs   = $options['notifs'][ $new_status ]['data'] ?? [];
    $order_number = $order->get_order_number();
    $fields       = [ [ 'name' => 'Order ID', 'value' => (string) $order_number, 'inline' => true ] ];

    if ( ! empty( $data_prefs['name'] ) ) {
        $customer_name = trim( $order->get_formatted_billing_full_name() );
        $fields[]      = [ 'name' => 'Customer', 'value' => $customer_name !== '' ? $customer_name : 'Guest', 'inline' => true ];
    }
    if ( ! empty( $data_prefs['total'] ) ) {
        $fields[] = [ 'name' => 'Total', 'value' => $order->get_total() . ' ' . $order->get_currency(), 'inline' => true ];
    }
    if ( ! empty( $data_prefs['items'] ) ) {
        $fields[] = [ 'name' => 'Items', 'value' => (string) $order->get_item_count(), 'inline' => true ];
    }
    if ( ! empty( $data_prefs['email'] ) ) {
        $fields[] = [ 'name' => 'Email', 'value' => $order->get_billing_email() ?: 'N/A', 'inline' => true ];
    }
    if ( ! empty( $data_prefs['ip'] ) ) {
        $fields[] = [ 'name' => 'IP Address', 'value' => $order->get_customer_ip_address() ?: 'N/A', 'inline' => true ];
    }

    $status_label = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $new_status ) : $new_status;
    $old_label    = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $old_status ) : $old_status;

    cwdn_dispatch_discord_webhook(
        $new_status,
        '',
        [
            'title'       => "Order #{$order_number} is now {$status_label}",
            'url'         => $order->get_edit_order_url(),
            'description' => "Status changed from {$old_label} to {$status_label}.",
            'fields'      => $fields,
        ]
    );
}

// -----------------------------------------------------------------------------
// 5. NEW CUSTOMER HOOK
// -----------------------------------------------------------------------------
add_action( 'woocommerce_created_customer', 'cwdn_handle_new_customer', 10, 3 );
function cwdn_handle_new_customer( $customer_id, $new_customer_data = [], $password_generated = false ) {
    if ( ! cwdn_is_event_enabled( 'new_customer' ) ) {
        return;
    }

    $options    = cwdn_get_options();
    $data_prefs = $options['notifs']['new_customer']['data'] ?? [];
    $user       = get_userdata( $customer_id );
    if ( ! $user ) {
        return;
    }

    $fields = [
        [ 'name' => 'User ID', 'value' => (string) $customer_id, 'inline' => true ],
    ];

    if ( ! empty( $data_prefs['name'] ) ) {
        $full_name = trim( $user->first_name . ' ' . $user->last_name );
        if ( $full_name === '' ) {
            $full_name = $user->display_name ?: $user->user_login;
        }
        $fields[] = [ 'name' => 'Customer', 'value' => $full_name, 'inline' => true ];
    }
    if ( ! empty( $data_prefs['email'] ) ) {
        $email    = $user->user_email ?: ( $new_customer_data['user_email'] ?? '' );
        $fields[] = [ 'name' => 'Email', 'value' => $email ?: 'N/A', 'inline' => true ];
    }
    if ( ! empty( $data_prefs['ip'] ) ) {
        $ip       = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $fields[] = [ 'name' => 'IP Address', 'value' => $ip ?: 'N/A', 'inline' => true ];
    }

    $store_name = cwdn_decode_text( get_bloginfo( 'name' ) );

    cwdn_dispatch_discord_webhook(
        'new_customer',
        "[{$store_name}] New customer registered",
        [
            'title'  => "New Customer: {$user->user_login}",
            'url'    => get_edit_user_link( $customer_id ),
            'fields' => $fields,
        ]
    );
}

// -----------------------------------------------------------------------------
// 6. LOW STOCK / OUT OF STOCK HOOKS
// -----------------------------------------------------------------------------
add_action( 'woocommerce_low_stock', 'cwdn_handle_low_stock', 10, 1 );
function cwdn_handle_low_stock( $product ) {
    cwdn_send_stock_alert( $product, false );
}

add_action( 'woocommerce_no_stock', 'cwdn_handle_no_stock', 10, 1 );
function cwdn_handle_no_stock( $product ) {
    cwdn_send_stock_alert( $product, true );
}

function cwdn_send_stock_alert( $product, $is_out_of_stock = false ) {
    if ( ! cwdn_is_event_enabled( 'low_stock' ) || ! ( $product instanceof WC_Product ) ) {
        return;
    }

    $product_name = cwdn_decode_text( $product->get_formatted_name() ?: $product->get_name() );
    $sku          = $product->get_sku();
    $qty          = $product->get_stock_quantity();
    $edit_id      = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();

    $fields = [
        [ 'name' => 'Product', 'value' => $product_name, 'inline' => false ],
        [ 'name' => 'Stock Remaining', 'value' => ( $qty !== null ? (string) $qty : '0' ), 'inline' => true ],
    ];
    if ( $sku !== '' ) {
        $fields[] = [ 'name' => 'SKU', 'value' => $sku, 'inline' => true ];
    }

    $label      = $is_out_of_stock ? 'Out of Stock Alert' : 'Low Stock Alert';
    $store_name = cwdn_decode_text( get_bloginfo( 'name' ) );

    cwdn_dispatch_discord_webhook(
        'low_stock',
        "[{$store_name}] {$label}",
        [
            'title'  => "{$label}: " . cwdn_decode_text( $product->get_name() ),
            'url'    => get_edit_post_link( $edit_id, 'raw' ),
            'fields' => $fields,
        ]
    );
}

// -----------------------------------------------------------------------------
// 7. PRODUCT REVIEW HOOK
// -----------------------------------------------------------------------------
add_action( 'comment_post', 'cwdn_handle_new_review', 20, 3 );
function cwdn_handle_new_review( $comment_ID, $comment_approved, $commentdata ) {
    if ( ! cwdn_is_event_enabled( 'new_review' ) ) {
        return;
    }

    // Skip spam, trash, and replies (such as store owner responses)
    if ( $comment_approved === 'spam' || $comment_approved === 'trash' ) {
        return;
    }
    if ( ! empty( $commentdata['comment_parent'] ) ) {
        return;
    }

    $post_id = isset( $commentdata['comment_post_ID'] ) ? (int) $commentdata['comment_post_ID'] : 0;
    if ( get_post_type( $post_id ) !== 'product' ) {
        return;
    }

    $comment_type = isset( $commentdata['comment_type'] ) ? (string) $commentdata['comment_type'] : '';
    if ( $comment_type !== '' && $comment_type !== 'review' && $comment_type !== 'comment' ) {
        return;
    }

    $options    = cwdn_get_options();
    $data_prefs = $options['notifs']['new_review']['data'] ?? [];

    $rating       = get_comment_meta( $comment_ID, 'rating', true );
    $rating_int   = is_numeric( $rating ) ? max( 0, min( 5, (int) $rating ) ) : 0;
    $stars        = $rating_int > 0 ? str_repeat( '⭐', $rating_int ) : 'No rating';
    $review_title = cwdn_decode_text( get_comment_meta( $comment_ID, 'title', true ) );
    $product_name = cwdn_decode_text( get_the_title( $post_id ) );
    $review_body  = cwdn_decode_text( $commentdata['comment_content'] ?? '' );

    $fields = [
        [ 'name' => 'Product', 'value' => $product_name ?: "Product #{$post_id}", 'inline' => true ],
        [ 'name' => 'Rating',  'value' => $stars, 'inline' => true ],
        [ 'name' => 'Status',  'value' => ( (int) $comment_approved === 1 ? 'Approved' : 'Pending Moderation' ), 'inline' => true ],
    ];

    if ( ! empty( $data_prefs['name'] ) ) {
        $fields[] = [ 'name' => 'Author', 'value' => cwdn_decode_text( $commentdata['comment_author'] ?? '' ) ?: 'Anonymous', 'inline' => true ];
    }
    if ( ! empty( $data_prefs['email'] ) ) {
        $fields[] = [ 'name' => 'Email', 'value' => trim( (string) ( $commentdata['comment_author_email'] ?? '' ) ) ?: 'N/A', 'inline' => true ];
    }
    if ( ! empty( $data_prefs['ip'] ) ) {
        $fields[] = [ 'name' => 'IP Address', 'value' => trim( (string) ( $commentdata['comment_author_IP'] ?? '' ) ) ?: 'N/A', 'inline' => true ];
    }

    $embed_data = [
        'description' => $review_body,
        'url'         => get_comment_link( $comment_ID ),
        'fields'      => $fields,
    ];

    if ( $review_title === '' || strtolower( $review_title ) === '(no title)' ) {
        if ( empty( $data_prefs['hide_title'] ) ) {
            $embed_data['title'] = '(no title)';
        }
    } else {
        $embed_data['title'] = $review_title;
    }

    $store_name  = cwdn_decode_text( get_bloginfo( 'name' ) );
    $content_msg = $rating_int > 0
        ? "[{$store_name}] New {$rating_int}-star review"
        : "[{$store_name}] New product review";

    cwdn_dispatch_discord_webhook( 'new_review', $content_msg, $embed_data );
}