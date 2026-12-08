<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class HorizonAccessTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    private function basic(string $email): array
    {
        return ['Authorization' => 'Basic '.base64_encode($email.':password')];
    }

    public function test_anonymous_request_is_rejected(): void
    {
        $this->get('/horizon')->assertStatus(401);
    }

    public function test_bearer_token_alone_is_not_accepted(): void
    {
        $admin = $this->createAdminUser();
        $token = $admin->createToken('t')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)->get('/horizon')->assertStatus(401);
    }

    public function test_normal_user_is_forbidden(): void
    {
        $user = $this->createNormalUser();

        $this->withHeaders($this->basic($user->email))->get('/horizon')->assertForbidden();
    }

    public function test_admin_can_open_dashboard_even_in_local_environment(): void
    {
        $admin = $this->createAdminUser();
        $this->app['env'] = 'local';

        $this->withHeaders($this->basic($admin->email))->get('/horizon')->assertOk();
    }

    public function test_normal_user_is_forbidden_in_local_environment(): void
    {
        $user = $this->createNormalUser();
        $this->app['env'] = 'local';

        $this->withHeaders($this->basic($user->email))->get('/horizon')->assertForbidden();
    }
}
