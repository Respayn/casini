<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LandingPageLoginButtonTest extends TestCase
{
    #[Test]
    public function test_landing_page_renders_login_button_to_login_route(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Войти');
        $response->assertSee('Получить ранний доступ');
        $response->assertSee(route('login'), false);
    }
}
