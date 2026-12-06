<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Services\NotificationService;
use PHPUnit\Framework\TestCase;

final class NotificationServiceTest extends TestCase
{
    public function testBuildsNotificationWithSummaryReplyToAndEscaping(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
                ['key' => 'servizi', 'label' => 'Servizi', 'type' => 'checkbox'],
                ['key' => 'privacy', 'label' => 'Privacy', 'type' => 'privacy_consent'],
            ],
            [
                'name' => 'Contatti',
                'notify_enabled' => true,
                'notify_recipients' => ['info@edysma.com'],
                'notify_subject' => 'Richiesta da {nome} ({form_name})',
                'notify_reply_to_field' => 'email',
            ]
        );

        $service = new NotificationService();
        $msg = $service->buildNotification(
            $form,
            [
                'nome' => '<b>Mario</b>',
                'email' => 'mario@esempio.it',
                'servizi' => ['Web', 'SEO'],
                'privacy' => ['1'],
            ],
            'https://www.cliente.it/contatti',
            '05/12/2026 14:00'
        );

        $this->assertSame('Richiesta da <b>Mario</b> (Contatti)', $msg['subject']);
        $this->assertSame('mario@esempio.it', $msg['reply_to']);
        // Escape HTML rigoroso nel corpo HTML
        $this->assertStringNotContainsString('<b>Mario</b>', $msg['html']);
        $this->assertStringContainsString('&lt;b&gt;Mario&lt;/b&gt;', $msg['html']);
        $this->assertStringContainsString('Web, SEO', $msg['html']);
        $this->assertStringContainsString('Accettata', $msg['html']);
        $this->assertStringContainsString('https://www.cliente.it/contatti', $msg['html']);
        // Versione testo puro leggibile
        $this->assertStringContainsString('Servizi: Web, SEO', $msg['text']);
        $this->assertStringContainsString('Privacy: Accettata', $msg['text']);
    }

    public function testNotificationStripsNewlinesFromSubjectToPreventHeaderInjection(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            [
                'name' => 'Contatti',
                'notify_subject' => "Nuovo lead: {nome}\r\nBcc: evil@attacker.test",
            ]
        );

        $msg = (new NotificationService())->buildNotification($form, ['nome' => "Mario\r\nRossi"]);

        $this->assertStringNotContainsString("\r", $msg['subject']);
        $this->assertStringNotContainsString("\n", $msg['subject']);
    }

    public function testNotificationDoesNotDoubleExpandUserPlaceholders(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'segreto', 'label' => 'Segreto', 'type' => 'text'],
            ],
            [
                'name' => 'Test',
                'notify_subject' => 'Lead: {nome}',
            ]
        );

        $msg = (new NotificationService())->buildNotification($form, [
            'nome' => '{segreto}',
            'segreto' => 'NON_ESPANDERE',
        ]);

        $this->assertSame('Lead: {segreto}', $msg['subject']);
    }

    public function testBuildsAutoresponderWithPlaceholdersAndSummary(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
            ],
            [
                'name' => 'Richiesta Demo',
                'autoresponder_enabled' => true,
                'autoresponder_email_field' => 'email',
                'autoresponder_subject' => 'Grazie {nome} — {form_name}',
                'autoresponder_body' => "Ciao {nome},\nabbiamo ricevuto i tuoi dati:\n{riepilogo}",
            ]
        );

        $msg = (new NotificationService())->buildAutoresponder($form, [
            'nome' => 'Anna <script>',
            'email' => 'anna@esempio.it',
        ]);

        $this->assertSame('anna@esempio.it', $msg['to']);
        $this->assertSame('Grazie Anna <script> — Richiesta Demo', $msg['subject']);
        $this->assertStringContainsString('Ciao Anna &lt;script&gt;,', $msg['html']);
        $this->assertStringNotContainsString('<script>', $msg['html']);
        // {riepilogo} sostituito con tabella HTML e lista testo
        $this->assertStringNotContainsString('{riepilogo}', $msg['html']);
        $this->assertStringContainsString('<table', $msg['html']);
        $this->assertStringContainsString('Email: anna@esempio.it', $msg['text']);
    }

    public function testAutoresponderFailsWhenRecipientEmailMissing(): void
    {
        $form = Support::makeForm(
            [['key' => 'email', 'label' => 'Email', 'type' => 'email']],
            [
                'autoresponder_enabled' => true,
                'autoresponder_email_field' => 'email',
                'autoresponder_body' => 'Grazie!',
            ]
        );

        $this->expectException(\RuntimeException::class);
        (new NotificationService())->buildAutoresponder($form, ['email' => '']);
    }

    public function testFormActiveHelpers(): void
    {
        $form = Support::makeForm([], [
            'notify_enabled' => true,
            'notify_recipients' => ['a@b.it'],
            'autoresponder_enabled' => true,
            'autoresponder_email_field' => 'email',
            'autoresponder_body' => 'Grazie!',
        ]);

        $this->assertTrue($form->notifyActive());
        $this->assertTrue($form->autoresponderActive());

        $form->notify_recipients = [];
        $form->autoresponder_body = '   ';
        $this->assertFalse($form->notifyActive());
        $this->assertFalse($form->autoresponderActive());
    }

    public function testInterpolationSupportsCaseInsensitiveSpacesDoubleBracesAndLabelFallback(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'first_name', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Indirizzo Email', 'type' => 'email'],
            ],
            [
                'name' => 'Contatto Rapid',
                'notify_subject' => 'Lead da {{ Nome }} — { FORM_NAME } ({ first_name })',
                'autoresponder_enabled' => true,
                'autoresponder_email_field' => 'Email',
                'autoresponder_subject' => 'Ciao {NOME}!',
                'autoresponder_body' => "Gentile {{ nome }},\nemail: {indirizzo_email}\n\n{{ Riepilogo }}",
            ]
        );

        $payload = [
            'first_name' => 'Francesco',
            'email' => 'fcorsanello@edysma.com',
        ];

        $service = new NotificationService();

        $notif = $service->buildNotification($form, $payload);
        $this->assertSame('Lead da Francesco — Contatto Rapid (Francesco)', $notif['subject']);

        $auto = $service->buildAutoresponder($form, $payload);
        $this->assertSame('fcorsanello@edysma.com', $auto['to']);
        $this->assertSame('Ciao Francesco!', $auto['subject']);
        $this->assertStringContainsString('Gentile Francesco,', $auto['html']);
        $this->assertStringContainsString('email: fcorsanello@edysma.com', $auto['html']);
        $this->assertStringNotContainsString('Riepilogo', $auto['html']);
        $this->assertStringContainsString('<table', $auto['html']);
        $this->assertStringContainsString('Nome: Francesco', $auto['text']);
    }
}
