<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Принимает одноразовый код от ARTA SKYnet ID, обменивает его на данные пользователя
 * и создаёт или обновляет локальную копию учётки.
 */
class Artaid extends Controller
{
	public function auth(Request $request, ArtaidClient $client): JsonResponse
	{
		$code = $request->validate(['hash' => ['required', 'string', 'size:64']])['hash'];

		try {
			$response = $client->exchange($code);
			$remote = $response->json('user');

			if (! $response->ok() || ! is_array($remote)
				|| ! is_string($remote['id'] ?? null) || ! is_string($remote['email'] ?? null)) {
				return response()->json(['message' => 'Ошибка авторизации. Попробуйте войти ещё раз.'], 403);
			}

			$user = $this->sync($remote);
			$token = $user->createToken('web')->plainTextToken;
			Auth::login($user);

			return response()->json(['user' => $user, 'token' => $token]);
		} catch (ConflictHttpException $exception) {
			return response()->json(['message' => $exception->getMessage()], 409);
		} catch (ConnectionException $exception) {
			report($exception);

			return response()->json(['message' => 'ARTA SKYnet ID недоступен.'], 503);
		} catch (Throwable $exception) {
			report($exception);

			return response()->json(['message' => 'Не удалось завершить вход. Попробуйте ещё раз.'], 500);
		}
	}

	/**
	 * Находит локальную копию по связи в artaid_accounts (для старых записей — по почте среди
	 * ещё не связанных пользователей) и перезаписывает управляемые поля данными из ID.
	 */
	private function sync(array $remote): Model
	{
		/** @var class-string<Model> $model */
		$model = config('auth.providers.users.model');
		$emailColumn = config('artaid.attributes.email', 'email');

		return DB::transaction(function () use ($model, $remote, $emailColumn) {
			$account = ArtaidAccount::where('artaid_id', $remote['id'])->lockForUpdate()->first();
			$user = $account?->user;
			$emailOwner = $model::where($emailColumn, $remote['email'])->lockForUpdate()->first();

			if ($emailOwner && ($user ? ! $user->is($emailOwner) : $emailOwner->artaidAccount()->exists())) {
				throw new ConflictHttpException('Эта почта уже связана с другой учётной записью. Обратитесь к администратору сайта.');
			}

			$user ??= $emailOwner ?? new $model;

			foreach (config('artaid.attributes', []) as $field => $column) {
				if (array_key_exists($field, $remote)) {
					$user->setAttribute($column, $remote[$field]);
				}
			}

			$created = ! $user->exists;
			if ($created && ! $user->getAttribute('password')) {
				// Пароль локальной копии не используется: вход только через ID.
				$user->setAttribute('password', Hash::make(Str::random(64)));
			}

			// Данные пришли из ID: обратно их отправлять не нужно.
			$model::withoutArtaidPush(fn () => $user->save());

			$avatar = $this->avatarUrl($remote['avatar'] ?? null);
			$account = $user->artaidAccount()->updateOrCreate([], [
				'artaid_id' => $remote['id'],
				'roles' => $remote['roles'] ?? null,
				'avatar' => $avatar,
				'avatar_thumbhash' => $avatar ? $this->thumbhash($remote['avatar_thumbhash'] ?? null) : null,
				'synced_at' => now(),
			]);
			// Ответ /auth сериализует пользователя: связь должна отражать только что сохранённые данные.
			$user->setRelation('artaidAccount', $account);

			DB::afterCommit(fn () => $created ? $user->fireRegistredEvent() : $user->fireAuthorizedEvent());

			return $user;
		}, 3);
	}

	/**
	 * Ссылка на аватарку из ID, если это абсолютный http(s)-адрес: её выводят в src картинки
	 * на сайте, поэтому другие схемы (javascript:, data:) и относительные пути отбрасываются.
	 */
	private function avatarUrl(mixed $url): ?string
	{
		if (! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
			return null;
		}

		return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
	}

	/**
	 * ThumbHash аватарки в base64 (обычном или URL-safe) или null.
	 */
	private function thumbhash(mixed $hash): ?string
	{
		return is_string($hash) && preg_match('#\A[A-Za-z0-9+/_-]{5,252}={0,2}\z#', $hash) ? $hash : null;
	}
}
