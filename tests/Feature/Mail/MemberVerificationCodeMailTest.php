<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Mail\MemberVerificationCodeMail;
use Tests\TestCase;

class MemberVerificationCodeMailTest extends TestCase
{
    private function render(): string
    {
        return (new MemberVerificationCodeMail(
            firstName: 'Ada',
            code: '123456',
            expiresInMinutes: 10,
        ))->render();
    }

    public function test_it_renders_through_the_central_branded_layout(): void
    {
        $html = $this->render();

        $this->assertStringContainsString((string) config('iconic.brand.name'), $html);
        $this->assertStringContainsString((string) config('iconic.brand.primary_color'), $html);
        // Marker unique to the shared layout component.
        $this->assertStringContainsString('class="email-container"', $html);
    }

    public function test_it_renders_the_recipient_code_and_expiry(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('Ada', $html);
        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('10 minutes', $html);
    }
}
