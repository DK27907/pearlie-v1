# New facility onboarding

1. Create the hospital and its hospital administrator in the Super Admin area. Record the facility slug.
2. Sign in through `/h/{slug}/login` and open **Settings → Integrations → WhatsApp**.
3. Enter the Meta `phone_number_id`, App Secret, access token, and verify token. Save the settings; credential writes update the canonical integration record and the compatibility columns together.
4. Run `php artisan integrations:audit {slug}`. Resolve every `NO`, invalid value, or unreadable credential before continuing. Empty optional providers are reported but do not fail this audit.
5. Run `php artisan hospital:verify {slug}`. Continue only when every readiness check reports `PASS`.
6. Send `Hi` to the facility's WhatsApp number.
7. Review the tenant's notification log and production logs. Confirm the inbound webhook returned HTTP 200, the inbound job ran for the expected `hospital_id`, and the outbound Graph request returned 2xx with a message ID. Do not copy credential values into logs, tickets, or shell arguments.
