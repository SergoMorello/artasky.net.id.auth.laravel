# artaskynet/id

Sign-in through [ARTA SKYnet ID](https://id.artasky.net) for Laravel applications.

The package:

- registers a `POST /auth` route that exchanges a one-time code from ARTA SKYnet ID for the user's data;
- creates or updates the local copy of the user and issues a Sanctum token with a limited lifetime
  (and logs them into the session when the route runs with the `web` middleware);
- registers a signed `POST /artaid/webhook` route: ID notifies the site when a user's access, roles or data
  change, and the package updates the local copy and revokes tokens when access is closed;
- links local users to ID accounts through its own `artaid_accounts` table, leaving `users` untouched;
- sends changes to editable fields (name, phone, …) back to ID through a queued job.

## Requirements

- PHP 8.1+
- Laravel 9–12
- Laravel Sanctum
- A site registered in ARTA SKYnet ID (you need its **site ID** and **service key**)

## Installation

```bash
composer require artaskynet/id
```

The service provider is discovered automatically.

Run the package migrations:

```bash
php artisan migrate
```

## Configuration

Add the site credentials to `.env`:

```dotenv
ARTAID_URL=https://id.artasky.net
ARTAID_SITE_ID=your-site-uuid
ARTAID_SERVICE_KEY=sk_...
```

| Variable             | Default                  | Description                                                              |
|----------------------|--------------------------|--------------------------------------------------------------------------|
| `ARTAID_URL`         | `https://id.artasky.net` | ARTA SKYnet ID base URL.                                                 |
| `ARTAID_SITE_ID`     | —                        | Site UUID from the site card in ID. Pass it to the frontend widget.      |
| `ARTAID_SERVICE_KEY` | —                        | Site service key (`sk_…`). **Server-side only**, never expose it.        |
| `ARTAID_ROUTE`       | `/auth`                  | Route the frontend posts the code to.                                    |
| `ARTAID_PUSH`        | `true`                   | Send local changes to editable fields back to ID.                        |
| `ARTAID_GUARD`       | `web`                    | Guard used for the session sign-in when the request has a session.       |
| `ARTAID_TOKEN_TTL`   | `43200` (30 days)        | Lifetime of issued tokens in minutes; empty for tokens that never expire. |
| `ARTAID_ACCOUNT_ROUTE` | `/artaid/account`      | Prefix of the profile and company routes used by the widget; empty to turn them off. |

The service key is shown once when the site is added in ID. Issue a new one from the site card
("Issue new key") or with `php artisan sites:key {site}` on the ID server.

### Publishing the config

To change field mapping, middleware or other options, publish the config file:

```bash
php artisan vendor:publish --tag=artaid-config
```

This creates `config/artaid.php`. Options:

- `route`, `middleware` — path and middleware of the sign-in route (`throttle:20,1` by default).
- `guard` — guard for the session sign-in.
- `token.name`, `token.ttl` — name and lifetime (minutes) of issued tokens. Expired tokens of the user
  are deleted on every sign-in.
- `webhook.route`, `webhook.middleware`, `webhook.tolerance` — the route for ID notifications, its middleware
  and the allowed clock difference of the signature, in seconds. ID always posts to `{site url}/artaid/webhook`;
  set `route` to `null` only to turn notifications off.
- `attributes` — map of ID field => local `users` column. These columns are overwritten on every sign-in:
  ID owns the account, the local row only mirrors it.

  ```php
  'attributes' => [
      'email'       => 'email',
      'name'        => 'name',
      'is_admin'    => 'admin',
  ],
  ```

  Every mapped column must exist in your `users` table. The `last_name`, `middle_name` and `phone` fields
  are stored as `surname`, `patronymic` and `phone` in `artaid_accounts`. The name is also copied to
  `artaid_accounts.name`, so that table holds every user field from ID; the copy follows both sync from ID
  and edits of the name on the site.
- `editable` — ID fields the site may change itself. Email, password and roles can only be changed in ID.
- `push` — enable or disable sending changes back to ID.
- `timeout` — HTTP timeout for requests to ID, in seconds.

### Publishing the migration

The migration runs from the package automatically. To customise it, publish it into your app:

```bash
php artisan vendor:publish --tag=artaid-migrations
```

To publish both the config and the migration at once:

```bash
php artisan vendor:publish --tag=artaid
```

## Setting up the User model

Add the `hasArtaId` trait to the model set in `auth.providers.users.model`:

```php
use Artaskynet\Id\hasArtaId;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use hasArtaId;
}
```

The trait already includes `HasFactory`, `Notifiable` and Sanctum's `HasApiTokens`; remove them from your
model's own `use` list to avoid conflicts.

The package sets attributes directly, so the mapped columns don't need to be in `$fillable`.
Profile fields (`surname`/`last_name`, `patronymic`/`middle_name`, `phone`) obey `$fillable`/`$guarded`
in `fill()`, `update()` and `create()` like regular attributes: list them in `$fillable` to allow mass assignment.

## Sign-in flow

The package does not depend on any frontend stack: it works with Blade, Livewire, Inertia, a separate SPA
(React, Vue, …) or a mobile app. The frontend only needs two values and one HTTP request.

1. The frontend opens the ARTA SKYnet ID sign-in form using `ARTAID_URL` and `ARTAID_SITE_ID`
   (see [Passing settings to the frontend](#passing-settings-to-the-frontend)).
2. After sign-in, ID redirects the user to the site's `/auth/{code}` page.
3. The frontend posts the code to the package route:

   ```http
   POST /auth
   Content-Type: application/json

   { "hash": "<64-character code>" }
   ```

4. The package exchanges the code with ID, creates or updates the local user, issues a token and returns:

   ```json
   {
       "user": { "id": 1, "email": "user@example.com", "...": "..." },
       "token": "1|plain-text-sanctum-token"
   }
   ```

Errors: `422` invalid code format, `403` the code was rejected by ID or the site denies sign-in
(see [Denying sign-in locally](#denying-sign-in-locally)), `409` the email belongs to another linked user,
`429` too many attempts, `503` ID is unreachable.

Use whichever result fits your app:

- **Session (Blade, Livewire, Inertia, same-domain SPA):** add the `web` middleware in the config. The user is
  then logged into the `guard` (`web` by default) and the session ID is regenerated. Do not exclude the route
  from CSRF verification: otherwise another site could sign a visitor into someone else's account.

  ```php
  'middleware' => ['web', 'throttle:20,1'],
  ```

  Without a session (the default) the package only issues the token.

- **Token (separate SPA, mobile app, API clients):** store the returned Sanctum `token` and send it as
  `Authorization: Bearer <token>`. The session is not needed, so the middleware can stay empty or be `['api']`.

### Passing settings to the frontend

`ARTAID_URL` and `ARTAID_SITE_ID` are public values, so any way of delivering them to the browser works.
`ARTAID_SERVICE_KEY` must never be sent to the frontend.

**Blade / Livewire** — render them into the page:

```blade
<script>
    window.artaid = @json(['url' => config('artaid.url'), 'site_id' => config('artaid.site_id')]);
</script>
```

**Inertia** — share them as props in `HandleInertiaRequests::share()`:

```php
'artaid' => [
    'url'     => config('artaid.url'),
    'site_id' => config('artaid.site_id'),
],
```

**Separate SPA or mobile app** — either set them in the frontend's own build config, or expose them
from a route in your app:

```php
Route::get('/artaid/config', fn () => [
    'url'     => config('artaid.url'),
    'site_id' => config('artaid.site_id'),
]);
```

Example of sending the code from the `/auth/{code}` page in plain JavaScript:

```js
const code = location.pathname.split('/').pop();

const response = await fetch('/auth', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ hash: code }),
    credentials: 'include', // keep the session cookie (session mode)
});

const { user, token } = await response.json();
```

With the `web` middleware, also send the `X-XSRF-TOKEN` header (axios does this automatically).

### Matching existing users

On sign-in the user is looked up by the link in `artaid_accounts`. If there is none, an existing local user
with the same email who is not yet linked to any ID account is linked. Otherwise a new user is created with
a random password (local passwords are not used: sign-in only goes through ID).

### Denying sign-in locally

ID only issues codes to users who may sign in to sites. To apply the site's own rules (a local ban, a deleted
account), override `artaidSignInDenial()` in the model: return a message to refuse sign-in with `403`, or `null`.
By default soft-deleted users are refused.

```php
public function artaidSignInDenial(): ?string
{
    return $this->banned_at ? 'Your account on this site is blocked.' : null;
}
```

## Notifications from ID

When an administrator changes a user in ID (enables or disables them, changes roles or email, adds or removes
them as a site administrator), ID sends the current data to every site the user has signed in to:

```http
POST {site url}/artaid/webhook
X-Artaid-Signature: t=1765440000,v1=<hex>
Content-Type: application/json

{ "event": "user.updated", "user": { "id": "…", "email": "…", "is_admin": false, "roles": [], "version": 1765440000123456,
  "access": { "allowed": false, "reason": "…" }, "…": "…" } }
```

The package checks the signature: HMAC-SHA256 of `"{t}.{body}"` with the SHA-256 of `ARTAID_SERVICE_KEY` as the
key, and `t` no further than `webhook.tolerance` seconds from now. A notification older than the data the site
already has (by `version`) is skipped. Users who never signed in to the site are ignored.

Then the package:

- overwrites the mapped columns (`email`, `name`, `admin`, …), roles, avatar and profile fields, as on sign-in;
- when access is closed: stores the reason (`$user->artaidDenial()`), deletes all Sanctum tokens of the user
  and fires the `revoked` event. Sessions are up to the site: end them in the event handler if you use them.
  The next successful sign-in clears the reason.

The route has no `web` middleware: the request comes from the ID server, not a browser. If the site's backend is
not served at the site URL registered in ID, proxy `/artaid/webhook` to it.

## Companies

ID sends the companies a user owns or works in with the user's data: on sign-in and in every notification
(ID also notifies the sites of a company's people when the company or its staff change). An owner gets their own
companies in any review status; an employee gets only approved ones. The package keeps them in two tables of its own:

- `artaid_companies` — one row per company, keyed by its UUID in ID: `name`, `legal_form`, `logo`, `owner_artaid_id`,
  `status` (`pending`, `approved`, `rejected`) with `rejection_reason`, and the details: `website`, `phone`, `inn`,
  `kpp`, `ogrn`, `legal_address`, `bank_name`, `bik`, `bank_account`, `correspondent_account`;
- `artaid_company_members` — which linked account is in which company, with `role` (`owner`, `admin`, `employee`)
  and `position` (its name in ID, null for the owner).

A user's list is replaced as a whole on every sync, so someone who left a company drops out of it on the next
notification. Only users who have signed in to the site are there: the site knows no one else.

```php
$user->artaidCompanyIds();                                  // UUIDs of the user's companies
$user->artaidAccount->companies;                            // ArtaidCompany models, with pivot->role and pivot->position
User::inArtaidCompanies($user->artaidCompanyIds())->get();  // everyone on the site from the same companies
```

### Adding a company from the site

A user who signed in through ID can add a company from the site. ID creates it with the user as the owner and sends
it to review by ID administrators; until then it comes back with `status = pending`:

```php
$company = $user->createArtaidCompany($request->only(ArtaidCompany::DETAILS));
$company->isPending();   // true until an ID administrator approves or rejects it
```

The fields ID requires depend on the owner's region: in Russia `legal_form` is required (`ООО`, `АО`, `ПАО`, `ИП`,
`Самозанятый`, `Другая форма`) and the numbers must have the right length for it. ID's validation errors are thrown
as a `ValidationException` with the same field names, so a form gets them as usual. A logo is uploaded in ID itself.
When the decision is made, ID notifies the site and the company's status changes.

### Profile and companies in the widget

The widget can show a signed-in user their ID profile and a form for a new company (`ArtaId.profile()` and
`ArtaId.company()` in `id.artasky.net.form`). It talks to the site, never to ID: the package registers these routes
under `artaid.account.route` with `auth:sanctum`, and the site forwards the requests to ID with its service key.

| Route                                       | Does                                                                    |
|---------------------------------------------|-------------------------------------------------------------------------|
| `GET /artaid/account`                       | `{ user, editable, companies }` for the widget                          |
| `PATCH /artaid/account`                     | Saves `name`, `last_name`, `middle_name`, `phone` (only `artaid.editable` ones) through the model, so they reach ID as usual |
| `POST /artaid/account/companies`            | `createArtaidCompany()`; 201 with `company` and the fresh account       |
| `GET /artaid/account/companies/lookup?inn=` | Company details by INN from ID: 404 not found, 503 lookup unavailable  |

The widget sends the sign-in token (`Authorization: Bearer …`), so pass it the token you got from `/auth`.
INN lookup providers (DaData, Checko, API-ФНС) are configured by ID administrators in `/admin/company-lookup-providers`;
the site needs no keys of its own.

### Refreshing users from ID

Data arrives on sign-in and with notifications. To fetch it for users who have not signed in since the package
was updated (for example, to fill in their companies), run:

```bash
php artisan artaid:refresh             # every linked user
php artisan artaid:refresh --user=12   # only these local users
```

The command asks ID for each user (`GET /api/v1/sso/users/{id}` with the site key) and applies the answer as a
notification would, closed access included.

## Events

Model events are fired after the transaction commits:

```php
// In AppServiceProvider::boot() or the model's booted()
User::registred(function (User $user) {
    // first sign-in: a local user was created
});

User::authorized(function (User $user) {
    // sign-in of an existing user
});

User::revoked(function (User $user) {
    // ID closed access: tokens are already deleted, $user->artaidDenial() holds the reason
});

User::synced(function (User $user) {
    // data from ID was applied: on sign-in (before registred/authorized), by a notification or artaid:refresh;
    // companies are already up to date
});
```

## Syncing changes back to ID

Use the usual Eloquent model methods on a user linked to ID:

```php
$user->update([
    'surname' => 'Иванова',
    'patronymic' => 'Сергеевна',
    'phone' => '+7 900 000-00-00',
]);

$user->phone = null;
$user->save();
```

`last_name` and `middle_name` are also accepted as input aliases. Pass `null` to clear a field.
Read the current values as `$user->surname`, `$user->patronymic` and `$user->phone`. Add these
names to the model's `$appends` if they should be serialized and the local table has no such columns.
Use a model instance for writes so Eloquent calls the trait. Query-builder updates bypass the model.

After commit, `Artaskynet\Id\Jobs\PushUserToArtaid` sends the current values of the changed fields
to ID. The trait validates profile fields before writing and requires a linked account.

- A queue worker must be running (`php artisan queue:work`) unless you use the `sync` driver.
- The job retries up to 5 times with backoff on server or network errors.
- If ID rejects the change (4xx), it is logged and not retried; the local copy is realigned on the next sign-in
  or notification from ID.

To save changes without sending them to ID:

```php
User::withoutArtaidPush(fn () => $user->update(['phone' => $phone]));
```

To turn pushing off entirely, set `ARTAID_PUSH=false`.

## Helpers

```php
$user->artaidId();                          // ID account UUID, or null for a local-only user
$user->artaidAccount;                       // ArtaidAccount model (artaid_id, roles, avatar, avatar_thumbhash, denied_reason, synced_at)
$user->artaidDenial();                      // why ID closed access, or null
$user->artaidAccount?->roles;               // user's roles in ID at the last sign-in
$user->artaidAvatar();                      // absolute http(s) URL of the ID avatar at the last sign-in, or null
$user->artaidAvatarThumbhash();             // base64 ThumbHash of that avatar for a blurred placeholder, or null
User::whereArtaidId($uuid)->first();        // find a user by ID account UUID
$user->artaidCompanyIds();                  // UUIDs of the ID companies the user owns or works in
User::inArtaidCompanies($ids);              // scope: users of these companies
$user->isAdmin();                           // value of the `admin` column
```

## License

MIT
