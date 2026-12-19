<?php

namespace App\Console\Commands;

use App\User;
use Illuminate\Console\Command;

class CreateApiToken extends Command
{
	protected $signature = 'api:token {email : Email of the user the token belongs to} {--name=api : Label for the token}';

	protected $description = 'Create a bearer token for the write API (payments, match prices)';

	public function handle(): int
	{
		$user = User::where('email', $this->argument('email'))->first();

		if ( ! $user) {
			$this->error('No user with that email.');
			return self::FAILURE;
		}

		$token = $user->createToken($this->option('name'));

		$this->line('Token created. It will not be shown again:');
		$this->line($token->plainTextToken);

		return self::SUCCESS;
	}
}
