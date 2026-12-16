# artaskynet/id

Sign-in through [ARTA SKYnet ID](https://id.artasky.net) for Laravel applications.

## Requirements

- PHP 8.1+
- Laravel 9–12
- Laravel Sanctum

## Installation

```bash
composer require artaskynet/id
php artisan migrate
```

## Configuration

```dotenv
ARTAID_URL=https://id.artasky.net
ARTAID_SITE_ID=your-site-uuid
ARTAID_SERVICE_KEY=sk_...
```

| Variable               | Default                  | Description                                                  |
|------------------------|--------------------------|--------------------------------------------------------------|
| `ARTAID_URL`           | `https://id.artasky.net` | ARTA SKYnet ID base URL.                                     |
| `ARTAID_SITE_ID`       | —                        | Site UUID.                                                   |
| `ARTAID_SERVICE_KEY`   | —                        | Site service key. Server-side only.                          |
| `ARTAID_ROUTE`         | `/auth`                  | Sign-in route.                                               |
| `ARTAID_GUARD`         | `web`                    | Guard for the session sign-in.                               |
| `ARTAID_TOKEN_TTL`     | `43200`                  | Token lifetime in minutes; empty for no expiry.              |
| `ARTAID_ACCOUNT_ROUTE` | `/artaid/account`        | Prefix of the account routes; empty to turn them off.        |

Publish the config, the migration or both:

```bash
php artisan vendor:publish --tag=artaid-config
php artisan vendor:publish --tag=artaid-migrations
php artisan vendor:publish --tag=artaid
```

`config/artaid.php` options: `route`, `middleware`, `guard`, `token.name`, `token.ttl`, `webhook.route`,
`webhook.middleware`, `webhook.tolerance`, `attributes` (ID field => `users` column), `editable`, `timeout`.

## User model

```php
use Artaskynet\Id\hasArtaId;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use hasArtaId;
}
```

The trait includes `HasFactory`, `Notifiable` and `HasApiTokens`.

Optional override:

```php
public function artaidSignInDenial(): ?string
{
    return $this->banned_at ? 'Your account on this site is blocked.' : null;
}
```

## Routes

### `POST /auth`

```json
{ "hash": "<64-character code>" }
```

Response:

```json
{ "user": { "id": 1, "email": "user@example.com" }, "token": "1|..." }
```

Errors: `422`, `403`, `409`, `429`, `503`.

### `POST /artaid/webhook`

Called by ARTA SKYnet ID.

### Account (`auth:sanctum`, header `X-Artaid-Session`)

| Route                                       | Description                    |
|---------------------------------------------|--------------------------------|
| `GET /artaid/account`                       | `{ user, editable, companies }` |
| `PATCH /artaid/account`                     | Update `name`, `last_name`, `middle_name`, `phone` |
| `POST /artaid/account/avatar`               | Multipart `avatar` (JPEG, PNG, WebP, up to 2 MB) |
| `POST /artaid/account/companies`            | Create a company; `201 { company, user, editable, companies }` |
| `GET /artaid/account/companies/lookup?inn=` | Company details by INN         |
| `DELETE /artaid/account/session`            | Sign out; `204`                |

`403 { reason: "session" }` — the user key is missing or expired.

## Methods

```php
$user->artaidId();                          // ID account UUID or null
$user->artaidAccount;                       // ArtaidAccount model
$user->artaidDenial();                      // reason access was closed, or null
$user->artaidAvatar();                      // avatar URL or null
$user->artaidAvatarThumbhash();             // base64 ThumbHash or null
$user->artaidCompanyIds();                  // company UUIDs
$user->artaidAccount->companies;            // ArtaidCompany models (pivot: role, position)
$user->isAdmin();

$user->updateArtaidProfile(array $fields, string $session);
$user->updateArtaidAvatar($file, string $session);
$user->createArtaidCompany(array $details, string $session);

User::whereArtaidId($uuid)->first();
User::inArtaidCompanies($ids)->get();
```

## Events

```php
User::registred(fn (User $user) => ...);  // first sign-in
User::authorized(fn (User $user) => ...); // sign-in of an existing user
User::revoked(fn (User $user) => ...);    // access closed in ID
User::synced(fn (User $user) => ...);     // data from ID applied
```

## Commands

```bash
php artisan artaid:refresh
php artisan artaid:refresh --user=12
```

## License

MIT
