<?php
/** Customer management, reminders, and WordPress privacy integration. */
if (!defined('ABSPATH')) exit;

final class TroyMaya_Booking_Customers {
    const CRON = 'troymaya_booking_customer_maintenance';

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON)) wp_schedule_event(time() + 60, 'hourly', self::CRON);
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CRON);
    }

    public static function zone_name($value) {
        return is_string($value) && in_array($value, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)
            ? $value : TroyMaya_Booking_Core::settings()['zone'];
    }

    public static function when($row) {
        $zone = new DateTimeZone(self::zone_name($row->customer_zone));
        return wp_date('D, M j, Y g:i A T', (int) $row->starts, $zone) . ' to ' . wp_date('D, M j g:i A T', (int) $row->ends, $zone);
    }

    private static function token($row) {
        return $row->manage_seed ? hash_hmac('sha256', $row->id . ':' . $row->manage_seed, wp_salt('auth')) : '';
    }

    public static function link($row) {
        return $row->manage_seed ? add_query_arg('troymaya_booking_customer', '1', home_url('/')) . '#' . $row->id . '.' . self::token($row) : '';
    }

    public static function instructions($row) {
        $settings = TroyMaya_Booking_Core::settings();
        $message = $row->status === 'pending' ? $settings['payment_message'] : $settings['confirmed_message'];
        return strtr($message, ['{email}'=>$row->email, '{service}'=>$row->service, '{contact}'=>$settings['email']]);
    }

    private static function receipt_allowed($row) {
        return $row->status === 'pending' && $row->payment_ref &&
            (int)$row->starts > time() && (int)$row->created > time()-TroyMaya_Booking_Core::HOLD;
    }

    private static function receipt_valid($code) {
        return is_string($code) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 ._:\/-]{2,99}$/D',$code) &&
            !preg_match('/[0-9]{12,}/',preg_replace('/[ -]/','',$code));
    }

    public static function mail($row, $subject, $message, $payment = '') {
        if ($subject === 'Appointment confirmed') $message = trim($message . "\n\n" . self::instructions($row));
        $link = $row->status === 'cancelled' ? '' : self::link($row);
        $text = $row->service . "\n" . self::when($row) . "\nReference #" . $row->id . "\n\n" . $message;
        if ($link) $text .= "\n\nManage appointment: " . $link;
        if ($payment) $text .= "\n\nPayment: " . $payment;
        $text .= "\n\nContact: " . TroyMaya_Booking_Core::settings()['email'];
        return wp_mail($row->email, $subject . ' #' . $row->id, $text);
    }

    public static function external_available($start, $end) {
        $intervals = apply_filters('troymaya_booking_busy_intervals', [], $start, $end);
        if (is_wp_error($intervals)) return false;
        foreach ($intervals as $busy) {
            if ($start < $busy['ends'] && $end > $busy['starts']) return false;
        }
        return true;
    }

    public static function page() {
        if (get_query_var('troymaya_booking_customer') !== '1' && get_query_var('tmb_customer') !== '1') return;
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        wp_enqueue_style('troymaya-booking-customer', plugins_url('booking.css', __FILE__), [], TroyMaya_Booking_Core::VERSION);
        wp_enqueue_script('troymaya-booking-customer', plugins_url('manage.js', __FILE__), [], TroyMaya_Booking_Core::VERSION, true);
        ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Manage appointment</title><?php wp_print_styles(['troymaya-booking-customer']); ?></head>
        <body><main class="troymaya-booking" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"><h1>Manage appointment</h1><p role="status" aria-live="polite" class="troymaya-booking-message">Loading appointment…</p><p class="troymaya-booking-when"></p>
        <section class="troymaya-booking-receipt" hidden><h2>Outside payment</h2><a class="troymaya-booking-pay" target="_blank" rel="noopener noreferrer" hidden>Open payment page</a><p>After paying, paste the receipt or transaction reference. The business will check it before confirming your appointment. Enter only the reference code.</p><form class="troymaya-booking-form troymaya-booking-receipt-form"><label>Receipt or transaction reference<input name="receipt" maxlength="100" minlength="3" required></label><button class="troymaya-booking-submit" type="submit">Submit receipt</button></form></section>
        <form hidden class="troymaya-booking-form troymaya-booking-reschedule"><label>New host calendar date<input type="date" name="date" required></label><label>Available times<select name="start" required></select></label><button type="submit" class="troymaya-booking-submit">Reschedule</button></form>
        <button type="button" class="troymaya-booking-submit troymaya-booking-cancel" hidden>Cancel appointment</button><noscript>Please enable JavaScript or contact the business to manage this appointment.</noscript></main><?php wp_print_scripts(['troymaya-booking-customer']); ?></body></html><?php
        exit;
    }

    public static function manage() {
        TroyMaya_Booking_Core::verify();
        TroyMaya_Booking_Core::rate('customer', 100, 600);
        global $wpdb;
        $table = TroyMaya_Booking_Core::table();
        $id = absint(TroyMaya_Booking_Core::post('id'));
        $token = TroyMaya_Booking_Core::post('token');
        $op = TroyMaya_Booking_Core::post('operation');
        $mutating = in_array($op, ['cancel', 'move', 'receipt'], true);
        if ($mutating && !TroyMaya_Booking_Core::lock()) wp_send_json_error(['message'=>'Please try again in a moment.'],503);
        $data = []; $error = ''; $changed = false; $receipt_saved = false; $notify_receipt = false; $row = null;
        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", $table, $id));
            if (!$row || !$row->manage_seed || !hash_equals(self::token($row), $token)) {
                $error = 'The appointment link is invalid.';
            } else {
                $services = TroyMaya_Booking_Core::services();
                $service = $services[$row->service_key] ?? null;
                $can_cancel = (int)$row->starts > time() && in_array($row->status, ['confirmed','pending'], true);
                $can_move = $can_cancel && $row->status === 'confirmed' && $service;
                if ($op === 'receipt' && self::receipt_allowed($row)) {
                    $code = trim(TroyMaya_Booking_Core::post('receipt'));
                    if (!self::receipt_valid($code)) $error = 'Enter a receipt reference of 3–100 characters. Please leave out card or account numbers.';
                    elseif ($row->receipt_ref === $code) $receipt_saved = true;
                    elseif ($wpdb->update($table, ['receipt_ref'=>$code], ['id'=>$id]) === 1) {
                        $notify_receipt = $row->receipt_ref === '';
                        $row->receipt_ref = $code;
                        $receipt_saved = true;
                    } else $error = 'The receipt was not saved. Please try again.';
                } elseif ($op === 'cancel' && $can_cancel) {
                    $changed = $wpdb->update($table, ['status'=>'cancelled'], ['id'=>$id]) === 1;
                    if ($changed) $row->status = 'cancelled';
                } elseif (in_array($op, ['slots','move'], true) && $can_move) {
                    $slots = TroyMaya_Booking_Core::slots(TroyMaya_Booking_Core::post('date'), $service, $id, true, $op === 'slots');
                    if (is_wp_error($slots)) $error = $slots->get_error_message();
                    else {
                        $data['slots'] = $slots;
                        $start = TroyMaya_Booking_Core::post('start');
                        if ($op === 'move' && ctype_digit($start) && in_array((int)$start, array_column($slots, 'start'), true) && (int)$start !== (int)$row->starts) {
                            $end = (int)$start + $service['duration'] * 60;
                            $changed = $wpdb->update($table, ['starts'=>(int)$start,'ends'=>$end,'reminder_at'=>0], ['id'=>$id]) === 1;
                            if ($changed) { $row->starts = (int)$start; $row->ends = $end; }
                        }
                    }
                }
                if ($mutating && !$changed && !$receipt_saved && !$error) $error = 'That change is no longer available. Reload and try again.';
                [$min, $max] = TroyMaya_Booking_Core::limits();
                $receipt_open = (bool)self::receipt_allowed($row);
                $payment = $receipt_open && !empty($service['url']) ? apply_filters('troymaya_booking_payment_url',$service['url'],$row,$service) : '';
                $data += ['receipt_open'=>$receipt_open,'receipt_received'=>$row->receipt_ref !== '','receipt_saved'=>$receipt_saved,'payment'=>$payment,
                          'expired'=>$row->status==='pending' && !$receipt_open,'when'=>self::when($row),'status'=>$row->status,'service'=>$row->service,'zone'=>self::zone_name($row->customer_zone),
                          'cancel'=>$can_cancel && $row->status !== 'cancelled','move'=>(bool)$can_move && $row->status !== 'cancelled','min'=>$min,'max'=>$max];
            }
            if ($changed) do_action('troymaya_booking_changed', $id);
        } finally { if ($mutating) TroyMaya_Booking_Core::unlock(); }
        if ($error) wp_send_json_error(['message'=>$error],409);
        if ($notify_receipt) {
            wp_mail(TroyMaya_Booking_Core::settings()['email'], 'Receipt submitted for booking #'.$id,
                "Review the transaction in your payment provider before confirming the booking.

".admin_url('admin.php?page=troymaya-booking'));
        }
        if ($changed) {
            $subject = $op === 'move' ? 'Appointment rescheduled' : 'Appointment cancelled';
            $data['email_sent'] = self::mail($row, $subject, $op === 'move' ? trim('Your new time is confirmed.' . "\n\n" . self::instructions($row)) : 'Contact the business about any payment or refund.');
            wp_mail(TroyMaya_Booking_Core::settings()['email'], $subject . ' #' . $id, $row->service . "\n" . self::when($row));
        }
        wp_send_json_success($data);
    }

    public static function reminders() {
        if (!TroyMaya_Booking_Core::ready()) return;
        if (!TroyMaya_Booking_Core::lock()) return;
        global $wpdb;
        $table = TroyMaya_Booking_Core::table();
        $sent = 0; $failed = 0; $complete = false;
        try {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status='confirmed' AND reminder_at=0 AND email<>'' AND starts>%d AND starts<=%d ORDER BY starts LIMIT 20", $table, time(), time()+DAY_IN_SECONDS));
            if ($wpdb->last_error) return;
            foreach ((array)$rows as $row) {
                if (self::mail($row, 'Appointment reminder', 'Your appointment is coming up.')) {
                    $updated = $wpdb->update($table, ['reminder_at'=>time()], ['id'=>(int)$row->id]);
                    if ($updated === 1) $sent++; else $failed++;
                } else { $failed++; }
            }
            $complete = true;
        } finally {
            update_option('troymaya_booking_health_reminders', ['at'=>time(),'sent'=>$sent,'failed'=>$failed,'complete'=>$complete], false);
            TroyMaya_Booking_Core::unlock();
        }
    }

    public static function export($email, $page = 1) {
        global $wpdb;
        $table = TroyMaya_Booking_Core::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE email=%s ORDER BY id LIMIT 50 OFFSET %d",$table,$email,max(0,$page-1)*50));
        $data = [];
        foreach ((array)$rows as $row) {
            $fields = ['Service'=>$row->service, 'Name'=>$row->customer, 'Email'=>$row->email, 'Time'=>self::when($row), 'Status'=>$row->status, 'Price'=>$row->price,'Receipt reference'=>$row->receipt_ref];
            $data[] = ['group_id'=>'troymaya-booking','group_label'=>'TroyMaya Booking','item_id'=>'booking-'.$row->id,
                       'data'=>array_map(static function ($key,$value) { return ['name'=>$key,'value'=>$value]; }, array_keys($fields), array_values($fields))];
        }
        return ['data'=>$data,'done'=>count($rows)<50];
    }

    public static function erase($email) {
        global $wpdb;
        $table = TroyMaya_Booking_Core::table();
        if (!TroyMaya_Booking_Core::lock()) return ['items_removed'=>false,'items_retained'=>true,'messages'=>['Booking database is busy. Retry the request.'],'done'=>true];
        try {
            $removed = $wpdb->query($wpdb->prepare("UPDATE %i SET customer='',email='',manage_seed='',customer_zone='',receipt_ref='' WHERE email=%s AND ends<%d", $table, $email, time()));
            $retained = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE email=%s", $table, $email));
        } finally { TroyMaya_Booking_Core::unlock(); }
        return ['items_removed'=>$removed>0,'items_retained'=>(bool)$retained || $removed === false,
                'messages'=>$removed === false ? ['Erasure failed. Retry the request.'] : ($retained ? ['Upcoming appointment records were retained for fulfillment.'] : []),'done'=>true];
    }
}

add_filter('query_vars', static function ($vars) { $vars[] = 'troymaya_booking_customer'; $vars[] = 'tmb_customer'; return $vars; }); // Pre-release management links.
add_action('template_redirect', ['TroyMaya_Booking_Customers','page']);
add_action('wp_ajax_troymaya_booking_customer', ['TroyMaya_Booking_Customers','manage']);
add_action('wp_ajax_nopriv_troymaya_booking_customer', ['TroyMaya_Booking_Customers','manage']);
add_action(TroyMaya_Booking_Customers::CRON, ['TroyMaya_Booking_Customers','reminders']);
add_filter('wp_privacy_personal_data_exporters', static function ($items) {
    $items['troymaya-booking'] = ['exporter_friendly_name'=>'TroyMaya Booking','callback'=>['TroyMaya_Booking_Customers','export']];
    return $items;
});
add_filter('wp_privacy_personal_data_erasers', static function ($items) {
    $items['troymaya-booking'] = ['eraser_friendly_name'=>'TroyMaya Booking','callback'=>['TroyMaya_Booking_Customers','erase']];
    return $items;
});

add_action('admin_init', static function () {
    if (function_exists('wp_add_privacy_policy_content')) {
        wp_add_privacy_policy_content('TroyMaya Booking',
            '<p>TroyMaya Booking stores appointment details, name, email time zone and any submitted payment receipt reference on this website. The address is used to send appointment and reminder emails. Ask the site operator about retention, payment processors, and any connected calendar services. This website’s privacy tools can export appointment records and remove personal details from past appointments.</p>');
    }
});
