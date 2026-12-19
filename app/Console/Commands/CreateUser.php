<?php

namespace App\Console\Commands;

use App\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateUser extends Command
{
	protected $signature = 'user:create {name : Display name} {email : Login email (must be unique)} {--token : Also create an API token for the user}';

	protected $description = 'Create a user (with a random password) who can be issued API tokens';

	public function handle(): int
	{
		$data = [
			'name' => $this->argument('name'),
			'email' => $this->argument('email'),
		];

		$validator = Validator::make($data, [
			'name' => 'required|string|max:255',
			'email' => 'required|email|max:255|unique:users,email',
		]);

		if ($validator->fails()) {
			foreach ($validator->errors()->all() as $error) {
				$this->error($error);
			}
			return self::FAILURE;
		}

		// API access is by token only, so nobody needs to know the password.
		$user = User::create($data + ['password' => bcrypt(Str::random(40))]);

		$this->info("Created user {$user->id} ({$user->email}).");

		if ($this->option('token')) {
			return $this->call('api:token', ['email' => $user->email]);
		}

		return self::SUCCESS;
	}
}
