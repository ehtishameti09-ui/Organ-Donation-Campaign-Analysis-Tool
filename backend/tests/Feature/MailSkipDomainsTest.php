<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * MAIL_SKIP_DOMAINS: mail to the demo data's made-up domains is dropped before it
 * reaches SMTP (App\Support\MailRecipientFilter).
 */
class MailSkipDomainsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
    }

    /** @return array<int, string> every recipient of every message the array transport received */
    private function delivered(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()
            ->flatMap(fn ($sent) => array_map(fn ($a) => $a->getAddress(), $sent->getEnvelope()->getRecipients()))
            ->all();
    }

    private function send(array $to, array $cc = []): void
    {
        Mail::raw('Body', function ($m) use ($to, $cc) {
            $m->to($to)->subject('Test');
            if ($cc) {
                $m->cc($cc);
            }
        });
    }

    public function test_nothing_is_filtered_when_the_setting_is_empty(): void
    {
        config(['mail.skip_domains' => '']);

        $this->send(['cmh@odcat.com']);

        $this->assertSame(['cmh@odcat.com'], $this->delivered());
    }

    public function test_mail_to_a_skipped_domain_is_not_sent(): void
    {
        config(['mail.skip_domains' => 'odcat.com, odcat-dataset.test']);

        $this->send(['cmh@odcat.com']);
        $this->send(['donor.12@odcat-dataset.test']);

        $this->assertSame([], $this->delivered());
    }

    public function test_subdomains_are_covered_but_lookalikes_are_not(): void
    {
        config(['mail.skip_domains' => 'odcat.com']);

        $this->send(['h1@dataset.odcat.com']);
        $this->send(['someone@notodcat.com']);

        $this->assertSame(['someone@notodcat.com'], $this->delivered());
    }

    public function test_real_recipients_still_get_mail_with_skipped_ones_removed(): void
    {
        config(['mail.skip_domains' => 'odcat.com']);

        $this->send(['patient@gmail.com', 'cmh@odcat.com'], ['dr.ali@odcat.com', 'family@yahoo.com']);

        $this->assertEqualsCanonicalizing(['patient@gmail.com', 'family@yahoo.com'], $this->delivered());
    }

    public function test_matching_ignores_case(): void
    {
        config(['mail.skip_domains' => 'ODCAT.com']);

        $this->send(['Admin@Odcat.COM']);

        $this->assertSame([], $this->delivered());
    }
}
