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

    public function testNotificationSupportsCustomBodyWithPlaceholdersAndSummary(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
                ['key' => 'allegato', 'label' => 'Allegato', 'type' => 'file'],
            ],
            [
                'name' => 'Contatti',
                'notify_enabled' => true,
                'notify_recipients' => ['info@edysma.com'],
                'notify_body' => "Ciao team,\nnuova richiesta da {nome} sul form {form_name}.\n\n{riepilogo}",
            ]
        );

        $msg = (new NotificationService())->buildNotification(
            $form,
            [
                'nome' => '<b>Giulia</b>',
                'email' => 'giulia@esempio.it',
                'allegato' => ['brochure.pdf'],
            ],
            'https://www.cliente.it/contatti',
            '10/12/2026 16:00',
            [
                ['field_key' => 'allegato', 'name' => 'brochure.pdf', 'url' => 'https://ecf.edysma.com/api/files/1?sig=abc'],
            ]
        );

        // Il testo personalizzato sostituisce l'intro standard
        $this->assertStringNotContainsString('È stata ricevuta una nuova compilazione', $msg['html']);
        $this->assertStringContainsString('nuova richiesta da &lt;b&gt;Giulia&lt;/b&gt; sul form Contatti.', $msg['html']);
        $this->assertStringNotContainsString('<b>Giulia</b>', $msg['html']);
        $this->assertStringNotContainsString('{riepilogo}', $msg['html']);
        // {riepilogo} include la tabella e i link firmati ai file
        $this->assertStringContainsString('<table', $msg['html']);
        $this->assertStringContainsString('https://ecf.edysma.com/api/files/1?sig=abc', $msg['html']);
        $this->assertStringContainsString('scaricabili dai link sopra', $msg['html']);
        // Footer metadata preservato
        $this->assertStringContainsString('10/12/2026 16:00', $msg['html']);
        $this->assertStringContainsString('https://www.cliente.it/contatti', $msg['html']);
        // Plain text coerente
        $this->assertStringContainsString('nuova richiesta da <b>Giulia</b> sul form Contatti.', $msg['text']);
        $this->assertStringContainsString('Email: giulia@esempio.it', $msg['text']);
        $this->assertStringContainsString('Pagina: https://www.cliente.it/contatti', $msg['text']);
    }

    public function testNotificationCustomBodyWithoutSummaryStillExposesSignedFileLinks(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'cv', 'label' => 'CV', 'type' => 'file'],
            ],
            [
                'name' => 'Candidature',
                'notify_enabled' => true,
                'notify_recipients' => ['hr@edysma.com'],
                'notify_body' => 'Nuova candidatura ricevuta da {nome}.',
            ]
        );

        $msg = (new NotificationService())->buildNotification(
            $form,
            ['nome' => 'Luca', 'cv' => ['cv.pdf']],
            null,
            '10/12/2026 16:15',
            [
                ['field_key' => 'cv', 'name' => 'cv.pdf', 'url' => 'https://ecf.edysma.com/api/files/7?sig=xyz'],
            ]
        );

        $this->assertStringContainsString('Nuova candidatura ricevuta da Luca.', $msg['html']);
        // Nessuna tabella di riepilogo nel corpo, ma il link firmato resta accessibile nel footer
        $this->assertStringNotContainsString('<th ', $msg['html']);
        $this->assertStringContainsString('https://ecf.edysma.com/api/files/7?sig=xyz', $msg['html']);
        $this->assertStringContainsString('cv.pdf', $msg['html']);
        $this->assertStringNotContainsString('scaricabili dai link sopra', $msg['html']);
        $this->assertStringContainsString('cv.pdf — https://ecf.edysma.com/api/files/7?sig=xyz', $msg['text']);
    }

    public function testNotificationBlankCustomBodyFallsBackToDefaultSummary(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            [
                'name' => 'Contatti',
                'notify_body' => "   \n  ",
            ]
        );

        $msg = (new NotificationService())->buildNotification($form, ['nome' => 'Marco']);

        $this->assertStringContainsString('È stata ricevuta una nuova compilazione per il form', $msg['html']);
        $this->assertStringContainsString('Nuova compilazione ricevuta per: Contatti', $msg['text']);
    }

    public function testNotificationSupportsCcBccDeduplicationAndCustomSender(): void
    {
        $form = Support::makeForm(
            [['key' => 'email', 'label' => 'Email', 'type' => 'email']],
            [
                'name' => 'Preventivi',
                'notify_enabled' => true,
                'notify_recipients' => ['info@cliente.it'],
                'notify_cc' => ['INFO@cliente.it', 'sales@cliente.it', 'Sales@Cliente.it', 'non-valida'],
                'notify_bcc' => ['sales@cliente.it', 'archivio@edysma.com', 'info@cliente.it'],
                'notify_from_name' => "Notifiche\r\nCliente",
                'notify_from_email' => 'noreply@edysma.com',
            ]
        );

        $msg = (new NotificationService())->buildNotification($form, ['email' => 'lead@esempio.it']);

        $this->assertSame(['sales@cliente.it'], $msg['cc']);
        $this->assertSame(['archivio@edysma.com'], $msg['bcc']);
        $this->assertSame('Notifiche Cliente', $msg['from_name']);
        $this->assertSame('noreply@edysma.com', $msg['from_email']);
    }

    public function testAutoresponderSupportsIndependentSenderAndReplyTo(): void
    {
        $form = Support::makeForm(
            [
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
            ],
            [
                'name' => 'Richiesta Info',
                'notify_from_name' => 'Sistema Interno',
                'notify_from_email' => 'internal@edysma.com',
                'autoresponder_enabled' => true,
                'autoresponder_email_field' => 'email',
                'autoresponder_from_name' => 'Arredo Bagno Mira',
                'autoresponder_from_email' => 'conferme@edysma.com',
                'autoresponder_reply_to' => 'info@arredobagnomira.it',
                'autoresponder_body' => 'Grazie {nome}!',
            ]
        );

        $msg = (new NotificationService())->buildAutoresponder($form, [
            'nome' => 'Sara',
            'email' => 'sara@esempio.it',
        ]);

        $this->assertSame('sara@esempio.it', $msg['to']);
        $this->assertSame('Arredo Bagno Mira', $msg['from_name']);
        $this->assertSame('conferme@edysma.com', $msg['from_email']);
        $this->assertSame('info@arredobagnomira.it', $msg['reply_to']);
    }
}
