# Standalone set-up

A minimal Laravel app whose only job is to receive tracked events: a tracking-only API. Use it
when the product sending events has no Laravel back-end of its own. Its front-end **server**
sends `interaction` events to this app's endpoint, and the rows are written to this app's
`activity_log`.

Install the package as in [Adding the package to a product](embedded.md), steps 1 to 5, in a
new Laravel app. Then set it up as below.

## The config

In `config/event-analytics.php`:

- **Events.** Keep the `interaction` events the front-end sends, and remove the rest. Only
  `interaction` events are accepted over HTTP; `server` events would never be used.
- **Middleware tracking** isn't needed: the app has no routes of its own to track.
- **`http.user_resolver`**: a resolver for the tokens your users are issued elsewhere (below),
  if events should be attributed to users. Without users, leave attribution off
  (`EVENT_ANALYTICS_ATTRIBUTION=false`) and leave `requires_auth` and `ability` unset.
- **`http.rate_limit_per_minute`**: set for the front-end server's total anonymous traffic
  (below).
- **`subjects`**, only if requests name subjects: the enum and its models must exist in this app
  (see [step 6](embedded.md#6-set-up-subjects-only-for-subjects-sent-over-http)).

The env switches take `true` or `false` only. An empty value is invalid and stops tracking with
an `InvalidConfigException` naming the key.

## Resolving users from tokens issued elsewhere

The default resolver reads Laravel's auth guard, which doesn't know tokens issued by another
system. Write a resolver that verifies the token the front-end server forwards and returns the
user, or `null` for an anonymous request:

```php
namespace App\Tracking;

use App\Models\User;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

final class ForwardedTokenResolver implements ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable
    {
        $token = $request->bearerToken();
        if ($token === null) {
            return null;
        }

        // Verify the token as the issuing system defines, and get the user's ID from it.
        $userId = app(VerifiesForwardedTokens::class)->userId($token);

        return $userId === null ? null : (new User)->forceFill(['id' => $userId]);
    }
}
```

Name it in `http.user_resolver`. `VerifiesForwardedTokens` stands for your own verification:
never trust a token you haven't verified. The row stores only the user model's class and key,
so the model needn't be loaded from a database. A resolver that throws is a driver error: the
request gets 404, nothing is written, and the error is reported.

## CORS

The endpoint is meant to be called by the front-end's **server**, not the browser. Server to
server calls need no CORS headers, so leave both of the package's routes out of `cors.paths` in
`config/cors.php` (by default it includes `api/*`).

If a browser calls the endpoint directly instead, each visitor can see the request and its data,
and you have to allow the front-end's origin in `cors.paths`. Never do this for the schema route:
its token must stay on the server.

## Rate limiting

The endpoint sees the front-end server's IP, not the visitors', so **all anonymous visitors share
one rate limit**. That keeps visitors' IPs away from this app, but anonymous visitors can't be
limited one by one. Set `http.rate_limit_per_minute` for the server's total anonymous traffic;
signed-in users each get their own limit. See
[Security](../CONVENTIONS/security.md#rate-limiting-and-the-ip-it-sees).

## Validate the config on deploy

```bash
php artisan event-analytics:list --validate
```

Run it in CI or as a deployment step. An invalid config makes the endpoint answer 404 to every
request, and on PHP-FPM logs an error line for each request until it is fixed.
