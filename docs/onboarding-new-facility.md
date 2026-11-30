# New facility onboarding

1. Create the hospital and its hospital administrator in the Super Admin area. Record the facility slug.
2. Sign in through `/h/{slug}/login` and open **Settings → Integrations → WhatsApp**.
3. Enter the Meta `phone_number_id`, App Secret, access token, and verify token. Save the settings; credential writes update the canonical integration record and the compatibility columns together.
4. Run `php artisan integrations:audit {slug}`. Resolve every `NO`, invalid value, or unreadable credential before continuing. Empty optional providers are reported but do not fail this audit.
5. Run `php artisan hospital:verify {slug}`. Continue only when every readiness check reports `PASS`.
6. If SMS reminders are enabled, configure SMS under **Settings > Integrations > SMS**, resolve all SMS audit errors, and verify a controlled delivery before enabling reminders. Booking confirmations must not promise SMS reminders when the provider is unavailable.
7. Test the chat flows with a dedicated test patient: complete a new booking using the WhatsApp **Yes** button, then test cancellation, rescheduling, and a human handoff followed by continuing the booking.
8. Send a Swahili message and a mixed Swahili/Sheng-English message. Confirm that replies use the patient's language and tone.
9. Send `Hi` to the facility's WhatsApp number.
10. Review the tenant's notification log and production logs. Confirm the inbound webhook returned HTTP 200, the inbound job ran for the expected `hospital_id`, and the outbound Graph request returned 2xx with a message ID. Do not copy credential values into logs, tickets, or shell arguments.
