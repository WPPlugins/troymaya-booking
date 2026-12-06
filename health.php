<?php
/** Local diagnostics. No telemetry, external requests or customer identifiers. */
if (!defined('ABSPATH')) exit;
final class TroyMaya_Booking_Health {
    public static function credit_enabled($settings) {
        return isset($settings['credit_opt_in']) && in_array($settings['credit_opt_in'], [1, '1', true], true);
    }
    public static function reminder_status($record, $next, $now) {
        if (!$next) return 'unscheduled';
        if (!is_array($record) || empty($record['at'])) return 'not_run';
        if (empty($record['complete'])) return 'incomplete';
        if (!empty($record['failed'])) return 'failed';
        if ($now - (int)$record['at'] > 7200) return 'stale';
        if (empty($record['sent'])) return 'no_due';
        return 'accepted';
    }
    public static function panel($settings) {
        if (!current_user_can('manage_options')) return;
        $services = TroyMaya_Booking_Core::services();
        $record = get_option('troymaya_booking_health_reminders', []);
        $status = self::reminder_status($record, wp_next_scheduled(TroyMaya_Booking_Customers::CRON), time());
        $labels = [
            'unscheduled'=>'Reminder job is not scheduled. Check activation and cron.',
            'not_run'=>'No completed run recorded yet. Check host cron after the first scheduled run.',
            'incomplete'=>'Last run did not finish. Check WordPress and database logs.',
            'failed'=>'Last run reported a mail or reminder-record failure. Review mail setup and recent bookings.',
            'stale'=>'No recent reminder run (over two hours). Check host cron.',
            'no_due'=>'Last run completed; no reminders were recorded as sent.',
            'accepted'=>'Last run recorded reminders accepted by WordPress mail. Inbox delivery is not verified.'
        ];
        echo '<h2>Booking Health</h2><p>Local checks only. Use a private test booking to verify real delivery and provider connections.</p><ul>';
        echo '<li>'.esc_html(count($services) ? 'Appointment types configured: '.count($services) : 'No appointment types configured. Add one before publishing.').'</li>';
        echo '<li>'.esc_html(!empty($settings['days']) ? 'At least one available weekday configured.' : 'No available weekdays configured.').'</li>';
        echo '<li>'.esc_html(is_email($settings['email']) ? 'Notification email format is valid; delivery not tested.' : 'Notification email is invalid.').'</li>';
        echo '<li>'.esc_html($labels[$status]).'</li>';
        if (is_array($record) && !empty($record['at'])) echo '<li>'.esc_html('Last reminder run (UTC): '.gmdate('Y-m-d H:i', (int)$record['at']).' | accepted and recorded: '.(int)($record['sent']??0).' | failures: '.(int)($record['failed']??0)).'</li>';
        echo '<li>Calendar and payment provider connectivity: not verified by these checks. Use provider test accounts.</li></ul>';
    }
}
