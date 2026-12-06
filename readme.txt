=== TroyMaya Booking ===
Contributors: troyocho
Tags: booking, appointments, scheduling, calendar
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take appointments through your WordPress site with configurable hours, local time display, and email confirmations.

== Description ==

TroyMaya Booking lets a business publish a booking form with the [troymaya_booking] shortcode. Set appointment types, duration, opening hours, blocked dates, minimum notice, a booking window, and optional prices.

* Show available times in the visitor's time zone.
* Take free bookings immediately. Send paid customers to an optional HTTPS payment page, then let them submit their receipt reference for review.
* Set minimum lead time in hours and minutes. Times inside the cutoff cannot be selected.
* Write separate on-page and email instructions for confirmed and pending bookings.
* Paste a shortcode for all services or for one appointment type.
* Customers can cancel and reschedule from a private link. An unpaid appointment must be confirmed before it can be rescheduled.
* Send confirmations and reminders with WordPress mail.
* Access WordPress tools for personal data export and erasure.

There is no account or subscription required for this plugin. The form uses its own site for scheduling and only opens an external payment site when the customer follows a link configured by the site operator. The booking dashboard requires administrator access.

== Installation ==

1. Install and activate TroyMaya Booking in WordPress.
2. Open TroyMaya Booking in the dashboard and enter your hours and appointment types. For a 30 minute free call, use `Intro call | 30 | Free |`.
3. Add `[troymaya_booking]` in a Shortcode block. For one service, add an optional fifth field such as `intro-call` to its setup line and copy the corresponding shortcode shown in the dashboard.
4. Test a booking, a conflicting booking and a cancellation in a private browser. Check delivery to the customer and owner.
5. Use MySQL or MariaDB with advisory locks available. Configure a scheduled call to WordPress cron if your site has low traffic.

== Frequently Asked Questions ==

= How long does a paid request hold a time? =

Up to 24 hours, or until the appointment begins. Customers can return from the payment page and submit a receipt reference while the hold is active. Verify the reference, actual amount and status in your processor before confirming manually. If someone pays after a hold expires, contact them to offer a new time or refund. Cancellation does not issue a refund.

= Where is customer data saved? =

Names, emails, time zones, any supplied receipt references, and booking records stay in your WordPress database. Use WordPress privacy export and erasure to answer customer requests. The eraser removes personal details from past bookings. Upcoming bookings are kept for fulfillment. Backups and connected services have their own retention. Removing the plugin preserves booking records.

= Can customers manage bookings made before version 0.2? =

The upgrade keeps those appointments and settings. Existing appointments lack a private customer link and can still be managed in the dashboard.

== Changelog ==

= 0.2.6 =
* Preserve service IDs for existing checkout links with bracketed query parameters and serialize database upgrades.

= 0.2.5 =
* Distinct plugin-specific identifiers, canonical sanitized service settings and legacy data migration.

= 0.2.3 =
* Revalidated compatibility with HelloBookIt Pro integrations.

= 0.2.2 =
* Optional promotional credit, disabled by default and removable in both editions.
* Local Booking Health panel with reminder run diagnostics.
* No external telemetry or new provider integrations.

= 0.2.1 =
* Show disabled slots inside the notice window and accept a lead time in hours and minutes.
* Collect payment receipt references for manual review from the private booking page.
* Add customizable customer instructions and appointment-specific shortcodes.

= 0.2.0 =
* Added visitor time zones, private customer management links, reminders and WordPress privacy integration.
* Added integration hooks for external calendar and payment verification.
* Improved availability checks and general business wording.

= 0.1.0 =
* Initial appointment, availability and manual payment workflow.
