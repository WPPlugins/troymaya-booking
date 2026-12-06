<?php
/**
 * Plugin Name: TroyMaya Booking
 * Description: Self-hosted appointments, availability and external payment links. Shortcode: [troymaya_booking].
 * Version: 0.2.6
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: TroyMaya
 * License: GPL-2.0-or-later
 * Text Domain: troymaya-booking
 */
if (!defined('ABSPATH')) exit;
final class TroyMaya_Booking_Core {
    const OPT = 'troymaya_booking_settings';
    const VERSION = '0.2.6';
    const HOLD = 86400;
    static function table() { global $wpdb; return $wpdb->prefix . 'troymaya_booking_bookings'; }
    static function defaults() { return ['credit_opt_in'=>0,'services'=>'','days'=>[1,2,3,4,5],'start'=>'09:00','end'=>'17:00','zone'=>'America/Chicago','blocked'=>'','email'=>get_option('admin_email'),'notice'=>1440,'horizon'=>30,'confirmed_message'=>'We will send meeting details to {email}.','payment_message'=>'After paying, return here or open your appointment email to submit the receipt reference.']; }
    static function settings() { return wp_parse_args(get_option(self::OPT, []), self::defaults()); }
    static function activate() {
        if (!self::lock()) {
            return false;
        }
        try {
            if (self::ready()) {
                TroyMaya_Booking_Customers::schedule();
                return true;
            }
            return self::upgrade_schema();
        } finally {
            self::unlock();
        }
    }
    private static function upgrade_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table=self::table(); $collate=$wpdb->get_charset_collate();
        // Upgrade the previous private/pre-release schema in place; never discard bookings.
        $legacy = $wpdb->prefix . 'tmb_bookings';
        $old_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy))) === $legacy;
        if ($wpdb->last_error) return false;
        $new_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
        if ($wpdb->last_error || ($old_exists && $new_exists)) return false;
        $old_settings = get_option('tmb_booking_settings', false);
        if (is_array($old_settings) && false === get_option(self::OPT, false)) {
            // Reconstruct the legacy service list from validated fields, not raw submitted text.
            $legacy_raw = (string)($old_settings['services'] ?? '');
            $legacy_valid = self::services($legacy_raw);
            $legacy_lines = array_filter(array_map('trim', preg_split('/\r?\n/', $legacy_raw)), 'strlen');
            if (count($legacy_lines) !== count($legacy_valid)) return false;
            $old_settings['services'] = self::canonical_services($legacy_valid);
            add_option(self::OPT, $old_settings);
        }
        if ($old_exists && false === $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $legacy, $table))) return false;
        $old_health = get_option('tmb_health_reminders', false);
        if (is_array($old_health)) add_option('troymaya_booking_health_reminders', $old_health, '', false);
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            service varchar(190) NOT NULL,
            starts bigint unsigned NOT NULL,
            ends bigint unsigned NOT NULL,
            created bigint unsigned NOT NULL,
            customer varchar(190) NOT NULL,
            email varchar(190) NOT NULL,
            status varchar(20) NOT NULL,
            price varchar(80) NOT NULL,
            service_key varchar(20) NOT NULL DEFAULT '',
            manage_seed varchar(64) NOT NULL DEFAULT '',
            customer_zone varchar(80) NOT NULL DEFAULT '',
            reminder_at bigint unsigned NOT NULL DEFAULT 0,
            payment_ref varchar(64) NOT NULL DEFAULT '',
            receipt_ref varchar(100) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY time_status (starts,ends,status),
            KEY payment_ref (payment_ref),
            KEY customer_email (email)
        ) $collate;");
        add_option(self::OPT,self::defaults());
        $wpdb->get_results($wpdb->prepare("SELECT service_key, manage_seed, customer_zone, reminder_at, payment_ref, receipt_ref FROM %i LIMIT 0",$table));
        if ($wpdb->last_error) return false;
        update_option('troymaya_booking_schema', self::VERSION, false);
        wp_clear_scheduled_hook('tmb_customer_maintenance'); // Retire the pre-release cron hook.
        TroyMaya_Booking_Customers::schedule();
        return true;
    }
    static function tz() { return new DateTimeZone(self::settings()['zone']); }
    static function services($raw=null) {
        $result=[]; $slugs=[]; $raw=$raw===null?self::settings()['services']:$raw;
        foreach (preg_split('/\r?\n/',(string)$raw) as $line) {
            if (!trim($line)) continue;
            $p=array_map('trim',explode('|',$line));
            if (count($p)<4 || count($p)>5) continue;
            [$name,$duration,$price,$url]=$p;
            $slug = $p[4] ?? '';
            if ($slug !== '' && sanitize_key($slug) !== $slug) continue;
            if ($slug && (!preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/D',$slug) || isset($slugs[$slug]))) continue;
            $name=sanitize_text_field($name); $price=sanitize_text_field($price); $d=(int)$duration;
            if (!$name || strpbrk($name . $price, "|\r\n") !== false || strlen($name)>190 || strlen($price)>80 || !ctype_digit($duration) || $d<15 || $d>480 || $d%15) continue;
            if ($url && (!filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)wp_parse_url($url,PHP_URL_SCHEME))!=='https' || !wp_parse_url($url,PHP_URL_HOST))) continue;
            if (!$url && $price!=='' && strtolower($price)!=='free' && $price!=='$0') continue;
            if ($url && (!$price || null !== wp_parse_url($url, PHP_URL_USER) || null !== wp_parse_url($url, PHP_URL_PASS))) continue;
            $clean_url = esc_url_raw($url, ['https']);
            // WordPress encodes brackets in query parameters. Keep the validated
            // spelling for stable service IDs and use the cleaned URL for checkout.
            $brackets = ['[' => '%5B', ']' => '%5D'];
            if (strtr($clean_url, $brackets) !== strtr($url, $brackets)) continue;
            $id=substr(hash('sha256',$name.'|'.$d.'|'.$price.'|'.$url),0,20);
            if ($slug) $slugs[$slug] = true;
            $result[$id]=['slug'=>$slug,'name'=>$name,'duration'=>$d,'price'=>$price?:'Free','url'=>$clean_url, 'stored_url'=>$url, 'stored_price'=>$price];
        }
        return $result;
    }
    static function canonical_services($services) {
        $lines = [];
        foreach ($services as $service) {
            $lines[] = implode(' | ', [$service['name'], $service['duration'], $service['stored_price'], $service['stored_url'], $service['slug']]);
        }
        return implode("\n", $lines);
    }
    static function ready() { return get_option('troymaya_booking_schema') === self::VERSION; }
    static function conflict($start,$end,$exclude=0) {
        global $wpdb; $table=self::table();
        $n=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE starts < %d AND ends > %d AND id <> %d AND (status='confirmed' OR (status='pending' AND created > %d))",$table,$end,$start,$exclude,time()-self::HOLD));
        if ($n===null || $wpdb->last_error) return true;
        return (int)$n>0;
    }
    static function lock() { global $wpdb; return (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)',self::lock_name()))==='1'; }
    static function lock_name() { global $wpdb; return 'troymaya_booking_'.substr(hash('sha256',DB_NAME.'|'.$wpdb->prefix),0,40); }
    static function unlock() { global $wpdb; $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',self::lock_name())); }
    static function date_ok($date) { return is_string($date)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)&&checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)); }
    static function limits() {
        $s=self::settings(); $today=new DateTimeImmutable('today',self::tz());
        return [$today->format('Y-m-d'),$today->modify('+'.(int)$s['horizon'].' days')->format('Y-m-d')];
    }
    static function notice_cutoff($notice) {
        return time() + max(1, (int)$notice * MINUTE_IN_SECONDS);
    }

    static function slots($date,$service,$exclude=0,$availability=true,$show_notice=false) {
        $s=self::settings(); $zone=self::tz(); [$min,$max]=self::limits();
        if (!self::date_ok($date)||$date<$min||$date>$max) return [];
        $day=new DateTimeImmutable($date.' 00:00',$zone);
        if (!in_array((int)$day->format('N'),array_map('intval',$s['days']),true) || in_array($date,preg_split('/[\s,]+/',trim($s['blocked'])),true)) return [];
        $start=new DateTimeImmutable($date.' '.$s['start'],$zone); $close=new DateTimeImmutable($date.' '.$s['end'],$zone);
        $out=[]; $duration=$service['duration']*60; $cutoff=self::notice_cutoff($s['notice']);
        $busy = $availability ? apply_filters('troymaya_booking_busy_intervals', [], $start->getTimestamp(), $close->getTimestamp()) : [];
        if (is_wp_error($busy)) return $busy;
        global $wpdb;
        $table = self::table();
        $local = $wpdb->get_results($wpdb->prepare("SELECT starts,ends FROM %i WHERE starts < %d AND ends > %d AND id <> %d AND (status='confirmed' OR (status='pending' AND created > %d))",$table, $close->getTimestamp(), $start->getTimestamp(), $exclude, time()-self::HOLD), ARRAY_A);
        if (!is_array($local) || $wpdb->last_error) return new WP_Error('availability', 'Availability could not be checked. Please try again.');
        $busy = array_merge($busy, $local);
        // Absolute timestamps handle time-zone transitions; no overnight availability.
        for($t=$start->getTimestamp(); $t+$duration<=$close->getTimestamp(); $t+=900) {
            if ($t < $cutoff) {
                if ($show_notice) $out[]=['start'=>$t,'label'=>wp_date('g:i A T',$t,$zone),'disabled'=>true];
                continue;
            }
            foreach ($busy as $interval) {
                if ($t < $interval['ends'] && $t + $duration > $interval['starts']) continue 2;
            }
            $out[]=['start'=>$t,'label'=>wp_date('g:i A T',$t,$zone)];
        }
        return $out;
    }
    // Callers verify the matching AJAX or administrator nonce before use.
    static function post($key) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the calling handler.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }
    static function post_textarea($key) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the calling handler.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : '';
    }
    static function post_email($key) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the calling handler.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_email(wp_unslash($_POST[$key])) : '';
    }
    static function bootstrap() {
        nocache_headers(); if (!self::ready()) wp_send_json_error(['message'=>'Booking database requires administrator attention.'],503); $s=self::settings(); [$min,$max]=self::limits(); $public=[];
        foreach(self::services() as $id=>$service) { $service['paid']=(bool)$service['url']; unset($service['url'], $service['stored_price'], $service['stored_url']); $public[]=['id'=>$id]+$service; }
        wp_send_json_success(['nonce'=>wp_create_nonce('troymaya_booking_public'),'services'=>$public,'min'=>$min,'max'=>$max,'zone'=>$s['zone'],'notice'=>(int)$s['notice'],
            'first_date'=>wp_date('Y-m-d',self::notice_cutoff($s['notice']),self::tz())]);
    }
    static function verify() { nocache_headers(); if (!self::ready()) wp_send_json_error(['message'=>'Booking database requires administrator attention.'],503); if(!check_ajax_referer('troymaya_booking_public','nonce',false)) wp_send_json_error(['message'=>'Please reload the booking form and try again.'],403); }
    static function rate($bucket,$max,$seconds) {
        $ip=isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? filter_var(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])), FILTER_VALIDATE_IP) : '';
        $key='troymaya_booking_'.hash_hmac('sha256',$bucket.'|'.$ip,wp_salt('nonce'));
        $n=(int)get_transient($key); if($n>=$max) wp_send_json_error(['message'=>'Too many attempts. Please try again later.'],429);
        set_transient($key,$n+1,$seconds);
    }
    static function get_slots() {
        self::verify(); self::rate('slots',180,600); $services=self::services(); $id=self::post('service');
        if(!isset($services[$id])) wp_send_json_error(['message'=>'Choose an appointment type.'],400);
        $slots = self::slots(self::post('date'),$services[$id],0,true,true);
        if (is_wp_error($slots)) wp_send_json_error(['message'=>$slots->get_error_message()],503);
        wp_send_json_success($slots);
    }
    static function book() {
        self::verify(); self::rate('book',8,3600);
        if(self::post('website')!=='') wp_send_json_error(['message'=>'Unable to complete booking.'],400);
        $services=self::services(); $id=self::post('service'); $date=self::post('date'); $start_raw=self::post('start');
        $name=sanitize_text_field(self::post('name')); $email=self::post_email('email');
        if(!isset($services[$id])||!self::date_ok($date)||!ctype_digit($start_raw)||!$name||strlen($name)>190||!is_email($email)||strlen($email)>190||self::post('consent')!=='1') wp_send_json_error(['message'=>'Please complete all required fields.'],400);
        $start=(int)$start_raw; $service=$services[$id]; $end=$start+$service['duration']*60;
        if(!self::lock()) wp_send_json_error(['message'=>'Booking is temporarily busy. Please try again.'],503);
        $error = ''; $booking = 0; $row = null;
        $status = $service['url'] ? 'pending' : 'confirmed';
        try {
            global $wpdb;
            $slots = self::slots($date, $service);
            if (is_wp_error($slots)) $error = $slots->get_error_message();
            elseif (!in_array($start, array_column($slots, 'start'), true)) $error = 'That time is no longer available. Please select another.';
            else {
                $row = (object) [
                    'service'=>$service['name'], 'service_key'=>$id, 'starts'=>$start, 'ends'=>$end,
                    'created'=>time(), 'customer'=>$name, 'email'=>$email, 'status'=>$status, 'price'=>$service['price'],
                    'manage_seed'=>bin2hex(random_bytes(24)), 'payment_ref'=>$service['url'] ? bin2hex(random_bytes(24)) : '',
                    'customer_zone'=>TroyMaya_Booking_Customers::zone_name(self::post('customer_zone')),
                ];
                if (!$wpdb->insert(self::table(), (array) $row)) $error = 'Could not save your appointment. Please try again.';
                else {
                    $row->id = $booking = (int) $wpdb->insert_id;
                    if ($status === 'confirmed') do_action('troymaya_booking_changed', $booking);
                }
            }
        } finally { self::unlock(); }
        if ($error) wp_send_json_error(['message'=>$error],409);
        $payment = $service['url'] ? apply_filters('troymaya_booking_payment_url', $service['url'], $row, $service) : '';
        $when = TroyMaya_Booking_Customers::when($row);
        $message = $status === 'pending'
            ? 'Your time is held for up to 24 hours, or until the appointment starts. Complete payment while the hold is active.'
            : 'Your appointment is booked.';
        $instructions = TroyMaya_Booking_Customers::instructions($row);
        $link = TroyMaya_Booking_Customers::link($row);
        $customer_mail = TroyMaya_Booking_Customers::mail($row, $status === 'pending' ? 'Appointment reserved' : 'Appointment confirmed', ($status === 'pending' ? trim($message . "\n\n" . $instructions) : $message), $payment);
        $owner_mail = wp_mail(self::settings()['email'],'New appointment #'.$booking,"$name ($email)\n{$service['name']}\n$when\nStatus: $status\n\nManage: ".admin_url('admin.php?page=troymaya-booking'));
        wp_send_json_success(['message'=>$message,'reference'=>$booking,'when'=>$when,'payment'=>$payment,'manage'=>$link,'instructions'=>$instructions,'email_sent'=>(bool)$customer_mail,'owner_notified'=>(bool)$owner_mail]);
    }
    static function when($a,$b) { $z=self::tz(); return wp_date('D, M j, Y g:i A T',$a,$z).' to '.wp_date('g:i A T',$b,$z); }
    static function menu() { add_menu_page('TroyMaya Booking','TroyMaya Booking','manage_options','troymaya-booking',[__CLASS__,'admin'],'dashicons-calendar-alt'); }
    static function save() {
        if(!current_user_can('manage_options')) wp_die('Forbidden', '', ['response'=>403]); check_admin_referer('troymaya_booking_save');
        if (!self::ready()) self::back('Booking database requires administrator attention.');
        // The pipe-delimited format contains URLs which can include percent escapes. Parse and sanitize each field before persistence.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is validated and sanitized by services(); only canonical output is stored.
        $raw = isset($_POST['services']) && is_string($_POST['services']) ? wp_unslash($_POST['services']) : '';
        if (strlen($raw)>24000) self::back('Appointment settings are too long.');
        $valid=self::services($raw);
        $lines=array_values(array_filter(array_map('trim',preg_split('/\r?\n/',$raw)),'strlen'));
        if(count($lines)!==count($valid)||count($lines)>25) self::back('Invalid or duplicate service lines. Check format, HTTPS links, duration and price.');
        $start=self::post('start'); $end=self::post('end'); $zone=self::post('zone'); $email=self::post_email('email');
        $clock='/^(?:[01]\d|2[0-3]):[0-5]\d$/D';
        if(!preg_match($clock,$start)||!preg_match($clock,$end)||$start>=$end||!in_array($zone,timezone_identifiers_list(),true)||!is_email($email)) self::back('Check opening hours, timezone and email.');
        $days = [];
        if (isset($_POST['days']) && is_array($_POST['days'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each raw array entry is strictly checked against the fixed weekday list.
            foreach (wp_unslash($_POST['days']) as $day) {
                if (!in_array($day, ['1','2','3','4','5','6','7'], true)) self::back('Invalid weekday.');
                $days[] = (int)$day;
            }
            $days = array_values(array_unique($days));
        }
        $blocked=trim(self::post_textarea('blocked')); foreach(preg_split('/[\s,]+/',$blocked,-1,PREG_SPLIT_NO_EMPTY) as $date) if(!self::date_ok($date)) self::back('Blocked dates must use YYYY-MM-DD.');
        $hours=self::post('notice_hours'); $minutes=self::post('notice_minutes');
        if (!ctype_digit($hours) || !ctype_digit($minutes) || (int)$hours>2160 || (int)$minutes>59) self::back('Enter minimum notice as hours and minutes.');
        $confirmed=self::post_textarea('confirmed_message');
        $pending=self::post_textarea('payment_message');
        if (strlen($confirmed)>1000 || strlen($pending)>1000) self::back('Keep each instruction message under 1,000 characters.');
        $horizon=self::post('horizon');
        if (!ctype_digit($horizon) || (int)$horizon<1 || (int)$horizon>90) self::back('Booking horizon must be 1–90 days.');
        $s=['credit_opt_in'=>self::post('credit_opt_in')==='1'?1:0,'confirmed_message'=>$confirmed,'payment_message'=>$pending,'services'=>self::canonical_services($valid),'days'=>$days,'start'=>$start,'end'=>$end,'zone'=>$zone,'blocked'=>$blocked,'email'=>$email,'notice'=>(int)$hours*60+(int)$minutes,'horizon'=>(int)$horizon];
        update_option(self::OPT,$s); self::back('Settings saved.');
    }
    static function back($message) { wp_safe_redirect(add_query_arg('troymaya_booking_msg',rawurlencode($message),admin_url('admin.php?page=troymaya-booking'))); exit; }
    static function manage() {
        if(!current_user_can('manage_options')) wp_die('Forbidden', '', ['response'=>403]); check_admin_referer('troymaya_booking_manage'); if (!self::ready()) self::back('Booking database requires administrator attention.');
        global $wpdb; $id=absint(self::post('id')); $operation=self::post('operation'); $table=self::table();
        if(!self::lock()) self::back('Booking is busy. Try again.');
        $msg='No changes made.'; $mail=null;
        try {
            $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$table,$id));
            if($r && $operation==='confirm' && $r->status==='pending') {
                if((int)$r->starts<=time()||self::conflict((int)$r->starts,(int)$r->ends,$id)||!TroyMaya_Booking_Customers::external_available((int)$r->starts,(int)$r->ends)) $msg='Cannot confirm: time is past or another booking overlaps.';
                elseif($wpdb->update($table,['status'=>'confirmed'],['id'=>$id],['%s'],['%d'])===1) {$msg='Appointment confirmed.';$mail=[$r->email,'TroyMaya appointment confirmed #'.$id,"Your {$r->service} appointment is confirmed.\n".self::when($r->starts,$r->ends)."\nMeeting details will be sent separately."];}
            } elseif($r&&$operation==='cancel'&&$r->status!=='cancelled') {
                if($wpdb->update($table,['status'=>'cancelled'],['id'=>$id],['%s'],['%d'])===1) {$msg='Appointment cancelled. Handle any refund separately.';$mail=[$r->email,'TroyMaya appointment cancelled #'.$id,"Your {$r->service} appointment has been cancelled.\nContact ".self::settings()['email']." for questions or payment/refund arrangements."];}
            } elseif($r&&$operation==='delete'&&$r->status==='cancelled') { if(apply_filters('troymaya_booking_can_delete_booking', true, $id) && $wpdb->delete($table,['id'=>$id],['%d'])) $msg='Cancelled appointment deleted.'; }
            if ($mail) do_action('troymaya_booking_changed', $id);
        } finally { self::unlock(); }
        if ($mail) {
            $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$table, $id));
            if ($r && !TroyMaya_Booking_Customers::mail($r, $r->status === 'cancelled' ? 'Appointment cancelled' : 'Appointment confirmed',
                $r->status === 'cancelled' ? 'Contact the business about any payment or refund.' : 'Your appointment is booked.')) $msg .= ' Email could not be sent; contact the customer manually.';
        }
        self::back($msg);
    }
    static function admin() {
        if(!current_user_can('manage_options')) return;
        if (!self::ready()) { echo '<div class="notice notice-error"><p>Booking database upgrade did not complete. Restore your backup or contact support before accepting bookings.</p></div>'; return; }
        $s=self::settings(); global $wpdb; $table=self::table(); $page=max(1,isset($_GET['troymaya_booking_page']) && is_string($_GET['troymaya_booking_page']) ? absint(sanitize_text_field(wp_unslash($_GET['troymaya_booking_page']))) : 1); $offset=($page-1)*50;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY created DESC LIMIT 50 OFFSET %d",$table,$offset)); $total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i",$table));
        ?> <div class="wrap"><h1>TroyMaya Booking</h1>
        <?php if(isset($_GET['troymaya_booking_msg'])&&is_string($_GET['troymaya_booking_msg'])): ?><div class="notice notice-info"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['troymaya_booking_msg']))); ?></p></div><?php endif; ?>
        <p>Add <code>[troymaya_booking]</code> to a Shortcode block. No booking is available until you configure services. Times use the configured host timezone; changing it changes displayed times, not saved appointment instants.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="troymaya_booking_save"><?php wp_nonce_field('troymaya_booking_save'); ?>
        <table class="form-table"><tr><th><label for="troymaya-booking-services">Appointment types</label></th><td><textarea id="troymaya-booking-services" name="services" rows="7" class="large-text code"><?php echo esc_textarea($s['services']); ?></textarea><p>One per line: <code>Name | minutes | price | HTTPS payment URL | optional shortcode ID</code>. Use multiples of 15 minutes (15–480). Example free: <code>Intro call | 30 | Free | | intro-call</code>. Paid services require an actual payment URL; use a distinct link per price. Do not paste an API key.</p></td></tr>
        <tr><th scope="row">Optional credit</th><td><label><input type="checkbox" name="credit_opt_in" value="1" <?php checked(TroyMaya_Booking_Health::credit_enabled($s)); ?>> Show “Powered by HelloBookIt” with a link to troymaya.com/book/ on booking forms.</label><p>Off by default in both Free and Pro. You can turn it off at any time. No tracking or external resources are loaded.</p></td></tr><tr><th scope="row">Embed codes</th><td><p>Paste into a WordPress Shortcode block:</p><p><code>[troymaya_booking]</code> shows all appointment types.</p>
        <?php foreach(self::services() as $item): if (!$item['slug']) continue; ?>
        <p><?php echo esc_html($item['name']); ?> <code><?php echo esc_html('[troymaya_booking service="'.$item['slug'].'"]'); ?></code></p>
        <?php endforeach; ?></td></tr>
        <tr><th scope="row">Minimum booking notice</th><td><label>Hours <input type="number" min="0" max="2160" name="notice_hours" value="<?php echo esc_attr((string)intdiv((int)$s['notice'],60)); ?>" required></label>
        <label>Minutes <input type="number" min="0" max="59" name="notice_minutes" value="<?php echo esc_attr((string)((int)$s['notice']%60)); ?>" required></label><p>For one day, use 24 hours. For two days, use 48. Times inside the notice window cannot be booked or selected when rescheduling.</p></td></tr>
        <?php foreach(['confirmed_message'=>'After confirmation','payment_message'=>'After reserving a paid appointment'] as $key=>$label): ?>
        <tr><th scope="row"><label for="troymaya-booking-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><textarea maxlength="1000" class="large-text" rows="3" id="troymaya-booking-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($key); ?>"><?php echo esc_textarea($s[$key]); ?></textarea><p>Shown on the confirmation page and in email. Use <code>{email}</code>, <code>{service}</code>, or <code>{contact}</code>.</p></td></tr>
        <?php endforeach; ?>
        <tr><th>Available days</th><td><?php foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $i=>$d): ?><label style="margin-right:12px"><input type="checkbox" name="days[]" value="<?php echo esc_attr((string)($i+1)); ?>" <?php checked(in_array($i+1,array_map('intval',$s['days']),true)); ?>><?php echo esc_html($d); ?></label><?php endforeach; ?></td></tr>
        <?php foreach(['start'=>'Opening time','end'=>'Closing time','zone'=>'Time zone','email'=>'Notification email','horizon'=>'Days ahead (1–90)','blocked'=>'Blocked dates (YYYY-MM-DD, separated by commas or spaces)'] as $key=>$label): ?>
        <tr><th><label for="troymaya-booking-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><input class="regular-text" id="troymaya-booking-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($key); ?>" type="<?php echo esc_attr(in_array($key,['start','end'])?'time':($key==='email'?'email':($key==='horizon'?'number':'text'))); ?>" value="<?php echo esc_attr($s[$key]); ?>"></td></tr><?php endforeach; ?></table><?php submit_button('Save booking settings'); ?></form>
        <?php TroyMaya_Booking_Health::panel($s); ?><h2>Appointments (<?php echo esc_html((string)$total); ?>)</h2><p>Pending paid requests hold the slot for 24 hours. Verify the actual payment before confirming. Expired requests do not block availability. Contact the customer if payment arrives after expiration. Cancelling does not refund payments. WordPress mail delivery depends on the site's mail configuration. Calendar conflicts are checked when a calendar integration is connected.</p>
        <div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>Ref / service</th><th>Appointment</th><th>Customer</th><th>Price / status</th><th>Actions</th></tr></thead><tbody>
        <?php foreach((array)$rows as $r): $expired=$r->status==='pending'&&(int)$r->created<=time()-self::HOLD; ?><tr><td>#<?php echo esc_html((string)(int)$r->id); ?> <?php echo esc_html($r->service); ?></td><td><?php echo esc_html(self::when($r->starts,$r->ends)); ?></td><td><?php echo esc_html($r->customer); ?><br><?php echo esc_html($r->email); ?></td><td><?php echo esc_html($r->price.' / '.($expired?'expired hold':$r->status)); ?><?php if ($r->receipt_ref !== ''): ?><br><strong>Receipt for review:</strong> <?php echo esc_html($r->receipt_ref); ?><?php endif; ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="troymaya_booking_manage"><input type="hidden" name="id" value="<?php echo esc_html((string)(int)$r->id); ?>"><?php wp_nonce_field('troymaya_booking_manage'); ?><?php if($r->status==='pending'): ?><button class="button" name="operation" value="confirm">Confirm (payment verified)</button> <?php endif; ?><?php if($r->status!=='cancelled'): ?><button class="button" name="operation" value="cancel">Cancel</button><?php else: ?><button class="button" name="operation" value="delete">Delete record</button><?php endif; ?></form></td></tr><?php endforeach; ?>
        <?php if(!$rows): ?><tr><td colspan="5">No appointments on this page.</td></tr><?php endif; ?></tbody></table></div><p><?php if($page>1): ?><a href="<?php echo esc_url(add_query_arg('troymaya_booking_page',$page-1,admin_url('admin.php?page=troymaya-booking'))); ?>">Previous</a> <?php endif; ?><?php if($page*50<$total): ?><a href="<?php echo esc_url(add_query_arg('troymaya_booking_page',$page+1,admin_url('admin.php?page=troymaya-booking'))); ?>">Next</a><?php endif; ?></p></div><?php
    }
    static function shortcode($attributes = []) {
        if (!self::ready()) return '<p>Booking is temporarily unavailable. Please contact the business.</p>';
        $attributes = shortcode_atts(['service'=>''], (array)$attributes, 'troymaya_booking');
        wp_enqueue_style('troymaya-booking',plugins_url('booking.css',__FILE__),[],self::VERSION);
        wp_enqueue_script('troymaya-booking',plugins_url('booking.js',__FILE__),[],self::VERSION,true);
        $privacy=get_privacy_policy_url(); $brand=apply_filters('troymaya_booking_brand', ['name'=>'', 'color'=>'#102b32']); $color=sanitize_hex_color($brand['color']); ob_start(); ?>
        <section class="troymaya-booking" data-service="<?php echo esc_attr(trim((string)$attributes['service'])); ?>" style="--troymaya-booking-dark:<?php echo esc_attr($color ?: '#102b32'); ?>" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
        <header><h2><?php
            /* translators: %s is the business name. */
            echo esc_html($brand['name'] ? sprintf(__('Book with %s', 'troymaya-booking'), $brand['name']) : __('Book an appointment', 'troymaya-booking')); ?></h2><p>Choose an appointment, find a time that works, and reserve your spot.</p></header>
        <form class="troymaya-booking-form" hidden><label>Appointment type<select name="service" required></select></label><label>Display time zone<select name="customer_zone"></select></label><p class="troymaya-booking-zone"></p><p class="troymaya-booking-notice"></p><label>Host calendar date<input name="date" type="date" required></label><fieldset><legend>Available times</legend><div class="troymaya-booking-slots"></div></fieldset>
        <label>Your name<input name="name" autocomplete="name" maxlength="190" required></label><label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" required></label><div class="troymaya-booking-trap" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <label class="troymaya-booking-consent"><input type="checkbox" name="consent" value="1" required><span>I agree to have my name and email stored and used to manage this appointment. <?php if($privacy): ?><a href="<?php echo esc_url($privacy); ?>" target="_blank" rel="noopener">Privacy policy</a>.<?php endif; ?></span></label>
        <p class="troymaya-booking-payment-note"></p><button class="troymaya-booking-submit" type="submit">Reserve appointment</button></form><div class="troymaya-booking-message" role="status" aria-live="polite">Loading booking calendar…</div><div class="troymaya-booking-result" hidden></div><noscript>Please enable JavaScript or contact the business to arrange a time.</noscript><?php if(TroyMaya_Booking_Health::credit_enabled(self::settings())): ?><p class="troymaya-booking-credit">Powered by <a href="https://troymaya.com/book/" rel="nofollow noopener">HelloBookIt</a></p><?php endif; ?></section><?php return ob_get_clean();
    }
}
require_once __DIR__ . '/health.php';
require_once __DIR__ . '/customers.php';
add_action('init', static function () { if (get_option('troymaya_booking_schema') !== TroyMaya_Booking_Core::VERSION) TroyMaya_Booking_Core::activate(); }, 1);
register_deactivation_hook(__FILE__, ['TroyMaya_Booking_Customers','deactivate']);
register_activation_hook(__FILE__,['TroyMaya_Booking_Core','activate']);
add_action('admin_menu',['TroyMaya_Booking_Core','menu']);
add_action('admin_post_troymaya_booking_save',['TroyMaya_Booking_Core','save']); add_action('admin_post_troymaya_booking_manage',['TroyMaya_Booking_Core','manage']);
add_shortcode('troymaya_booking',['TroyMaya_Booking_Core','shortcode']);
add_action('wp_enqueue_scripts', function(){ if(is_singular()){ $post=get_post(); if($post && has_shortcode($post->post_content,'troymaya_booking')) { wp_enqueue_style('troymaya-booking',plugins_url('booking.css',__FILE__),[],TroyMaya_Booking_Core::VERSION); wp_enqueue_script('troymaya-booking',plugins_url('booking.js',__FILE__),[],TroyMaya_Booking_Core::VERSION,true); } } });
foreach (['bootstrap', 'get_slots', 'book'] as $troymaya_booking_ajax_action) {
    add_action('wp_ajax_troymaya_booking_' . $troymaya_booking_ajax_action, ['TroyMaya_Booking_Core', $troymaya_booking_ajax_action]);
    add_action('wp_ajax_nopriv_troymaya_booking_' . $troymaya_booking_ajax_action, ['TroyMaya_Booking_Core', $troymaya_booking_ajax_action]);
}
