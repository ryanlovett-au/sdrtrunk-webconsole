<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Resend\Laravel\Transport\ResendTransportFactory;
use Tests\TestCase;

class MailTest extends TestCase
{
    public function test_resend_mailer_is_available(): void
    {
        config(['services.resend.key' => 're_test_key']);

        $this->assertInstanceOf(ResendTransportFactory::class, Mail::mailer('resend')->getSymfonyTransport());
    }

    public function test_resend_webhook_route_is_not_registered(): void
    {
        $this->post('/resend/webhook')->assertNotFound();
    }
}
