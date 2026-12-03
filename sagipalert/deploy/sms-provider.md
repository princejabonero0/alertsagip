# SMS Provider Integration

The default `SMS_PROVIDER=console` implementation writes to `storage/logs/sms.log` and does not contact an external service.

Implement `SagipAlert\Services\SmsProvider` and add a provider in `SmsService::provider()`.

## Semaphore

- Create a provider class that posts to the Semaphore API.
- Keep API key in `.env`, never in database or source control.
- Map provider response IDs to `sms_logs.provider_ref`.
- Mark provider delivery failures in `sms_logs.status` and `sms_logs.error`.

## Twilio

- Add Twilio's SDK or an HTTPS API client.
- Store Account SID and Auth Token in environment variables.
- Send an E.164 normalized number.
- Process delivery webhooks through an authenticated endpoint.

## Infobip

- Store API key and base URL in environment variables.
- Add `InfobipSmsProvider` using the provider interface.
- Map message IDs and delivery statuses to `sms_logs`.

No production SMS provider is enabled by default.
