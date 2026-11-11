<?php

namespace Artaskynet\Id;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Routing\Controller;

class Artaid extends Controller {

	private $user, $token;

	private function AuthLogin () {
		if (!$this->user) return;
		
		$user_model = config('auth.providers.users.model');
		
		$user = $user_model::unguarded(function () use ($user_model) {
			return $user_model::updateOrCreate(
				[
					'id' => $this->user['id'],
					'email' => $this->user['email'],
				],
				[
					'name' => $this->user['name'],
					'surname' => $this->user['surname'],
					'patronymic' => $this->user['patronymic'],
					'admin' => $this->user['admin'],
					'phone' => $this->user['phone'],
				]
			);
		});

		if ($user->wasRecentlyCreated) {
			$user->fireRegistredEvent();
		} else {
			$user->fireAuthorizedEvent();
		}

		Auth::loginUsingId($user->id);

		$token = $user->createToken('web');

		return $token->plainTextToken ?? '';
	}

	public function Auth (Request $req) {
		$response = Http::withOptions(["verify"=>false])->get("https://id.artasky.net/api/auth/" . $req->hash);
		if ($response->ok()) {
			$this->user = $response->json();
			$this->token = $this->AuthLogin();
			return [
				'user' => auth()->user(),
				'token' => $this->token
			];
		}
		throw new HttpException(403, "Error authorization");
	}
}
