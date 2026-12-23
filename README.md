# breakpoint/google-play-billing

Google Play Billing validation, Laravel integration, and Real-time Developer Notifications, for
Slopes.

It exists because the upstream `aporat/store-receipt-validator` deleted its `GooglePlay` namespace,
and because the Google-side code in Slopes Server had accumulated copy-pasted `Google_Client`
constructions and hardcoded package-name literals. This package owns all of that: one
`AndroidPublisher` client, typed responses, typed enums, and one RTDN controller that turns a
Pub/Sub push into a single typed event.

## Requirements

- PHP 8.2+
- Laravel 12 or 13 (`illuminate/support ^12.0|^13.0`)
- A Google Play service account JSON with the AndroidPublisher scope

## Installation

Private package, installed straight from this repository:

```jsonc
// composer.json
"repositories": [
    { "type": "vcs", "url": "https://github.com/breakpointstudio/google-play-billing" }
],
"require": {
    "breakpoint/google-play-billing": "^1.0"
}
```

The service provider is auto-discovered and deferred — it registers bindings and merges config, and
nothing more, because the host app owns the RTDN route.

```bash
php artisan vendor:publish --tag=google-play-billing-config   # optional
```

## Configuration

| Key | Env | Default |
| --- | --- | --- |
| `credentials_path` | `GOOGLE_PLAY_CREDENTIALS_PATH` | `storage_path('app/google_play_service.json')` |
| `package_name` | `GOOGLE_PLAY_PACKAGE_NAME` | `com.consumedbycode.slopes` |
| `application_name` | `GOOGLE_PLAY_APPLICATION_NAME` | `Slopes` |
| `http.connect_timeout` | `GOOGLE_PLAY_CONNECT_TIMEOUT` | `3` |
| `http.timeout` | `GOOGLE_PLAY_TIMEOUT` | `6` |
| `rtdn.dedupe_ttl` | `GOOGLE_PLAY_RTDN_DEDUPE_TTL` | `3600` |
| `rtdn.retries` | `GOOGLE_PLAY_RTDN_RETRIES` | `1` |
| `rtdn.retry_delay` | `GOOGLE_PLAY_RTDN_RETRY_DELAY` | `0` |
| `rtdn.push_auth.enabled` | `GOOGLE_PLAY_RTDN_PUSH_AUTH` | `false` |
| `rtdn.push_auth.audience` | `GOOGLE_PLAY_RTDN_PUSH_AUDIENCE` | `null` |
| `rtdn.push_auth.service_account_email` | `GOOGLE_PLAY_RTDN_PUSH_SERVICE_ACCOUNT` | `null` |

`http.*` bounds every call to Google. The client library itself sets no timeout at all, so without
these one hung request holds the caller until PHP gives up.

`retries`/`retry_delay` govern re-fetching the purchase from Google, which is routinely 503 for a
few seconds after a notification arrives. They default to a single attempt: a push subscription's ack
deadline (10s by default) is shorter than that 503 window, so sleeping through it inside the request
only converts a fast redelivery into a slow one. Raise them only for callers with no ack deadline.

## Validating a purchase

```php
use Breakpoint\GooglePlay\Validator;

$response = app(Validator::class)
    ->setProductId('year_sub')
    ->setPurchaseToken($token)
    ->validateSubscriptionV2();

$response->getExpiryTime();
$response->getSubscriptionState();   // typed enum
$response->getLinkedPurchaseToken();
```

Three entry points, all returning readonly response objects:

| Method | Endpoint | Response |
| --- | --- | --- |
| `validatePurchase()` | `purchases.products.get` | `PurchaseResponse` |
| `validateSubscription()` | `purchases.subscriptions.get` (v1) | `SubscriptionResponse` |
| `validateSubscriptionV2()` | `purchases.subscriptionsv2.get` | `SubscriptionV2Response` |

Prefer v2 for anything new: v1 cannot represent multi-line-item subscriptions, and Google is
steering everything toward v2.

Acknowledgement lives on the manager, since it is a write, not a read:

```php
app(\Breakpoint\GooglePlay\GooglePlayManager::class)->acknowledgeSubscription($productId, $token);
```

Unacknowledged purchases are auto-refunded and revoked by Google after three days, so this is not
optional.

## Real-time Developer Notifications

Point the Pub/Sub push subscription at a route of your choosing and hand it the invokable
controller:

```php
Route::post('webhooks/google/rtdn', \Breakpoint\GooglePlay\Http\RtdnController::class);
```

The controller decodes the Pub/Sub envelope, ignores notifications for another package, dedupes on
`messageId`, re-fetches the purchase from Google, and dispatches exactly one typed event from
`Breakpoint\GooglePlay\Events`.

Its status codes are a deliberate contract:

| Situation | Status | Why |
| --- | --- | --- |
| Push authentication on and the OIDC token missing or wrong | 401 | Not from our subscription |
| Malformed envelope | 422 | Not a Pub/Sub push; retrying will never help |
| Notification for another package | 200 (logged) | A 422 would be redelivered for the whole topic retention window and can never become deliverable |
| Notification type we do not model | 200 (logged) | A 422 here burns Google's retry budget on forward-compatibility |
| Redelivery of a `messageId` already handled | 200 (logged) | Pub/Sub delivers at least once |
| Google says the purchase token is gone (410) | 200 (logged, no event) | Retrying can never succeed |
| Re-fetch from Google failed | 503 | Pub/Sub should try again later, on its own backoff |
| A listener threw | 500 | Same — earn the retry rather than swallow the failure |

Listen for what you care about. Every event carries the decoded notification, and subscription events
also carry the re-fetched purchase:

```php
Event::listen(\Breakpoint\GooglePlay\Events\SubscriptionRenewed::class, RecordRenewal::class);
```

`UnknownNotification` is dispatched for anything unmodelled. A few cases are acknowledged with only a log line and no
event: another package, a redelivery, and a gone purchase token (410).

### Push authentication

Pub/Sub can attach an OIDC token to every push when the subscription is created with a service
account. Verification of that token is **off by default**, because a subscription without one
sends no `Authorization` header at all and enabling the check early rejects every notification.
Configure the subscription first, then set `GOOGLE_PLAY_RTDN_PUSH_AUTH=true` along with the
audience the subscription was created with and the service account's email. The re-fetch from
Google stays the hard guarantee either way — the token only proves who is calling.

## Testing

```bash
composer install
vendor/bin/phpunit
```

Testbench-based; no Google credentials or network access required. `tests/Support/` ships
`FakeValidator`, `FakeGooglePlayManager` and `Fixtures` — host applications are welcome to use them
rather than hand-rolling Google payloads.

## Versioning

Semver, tagged on `main`. Consumers pin `^1.0`.
