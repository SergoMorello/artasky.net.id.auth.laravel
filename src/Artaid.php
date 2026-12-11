<?php

namespace Artaskynet\Id;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Принимает одноразовый код от ARTA SKYnet ID, обменивает его на данные пользователя,
 * создаёт или обновляет локальную копию учётки и выдаёт токен.
 */
class Artaid extends Controller
{
	public function auth(Request $request, ArtaidClient $client, ArtaidUserSync $sync): JsonResponse
	{
		$code = $request->validate(['hash' => ['required', 'string', 'size:64']])['hash'];

		try {
			$response = $client->exchange($code);
			$remote = $response->json('user');

			if (! $response->ok() || ! ArtaidUserSync::valid($remote)) {
				return response()->json(['message' => 'Ошибка авторизации. Попробуйте войти ещё раз.'], 403);
			}

			$user = $sync->signIn($remote);
			$token = $this->issueToken($user);

			// Сессия есть, только если маршрут подключён с middleware web (и тогда защищён CSRF).
			if ($request->hasSession()) {
				Auth::guard(config('artaid.guard'))->login($user);
			}

			return response()->json(['user' => $user, 'token' => $token]);
		} catch (ConflictHttpException $exception) {
			return response()->json(['message' => $exception->getMessage()], 409);
		} catch (AccessDeniedHttpException $exception) {
			return response()->json(['message' => $exception->getMessage()], 403);
		} catch (ConnectionException $exception) {
			report($exception);

			return response()->json(['message' => 'ARTA SKYnet ID недоступен.'], 503);
		} catch (Throwable $exception) {
			report($exception);

			return response()->json(['message' => 'Не удалось завершить вход. Попробуйте ещё раз.'], 500);
		}
	}

	/**
	 * Выдаёт токен со сроком жизни из конфига и удаляет просроченные токены пользователя.
	 */
	private function issueToken(Model $user): string
	{
		$user->tokens()->where('expires_at', '<', now())->delete();

		$ttl = config('artaid.token.ttl');

		return $user->createToken(
			config('artaid.token.name', 'web'),
			['*'],
			$ttl ? now()->addMinutes((int) $ttl) : null,
		)->plainTextToken;
	}
}
