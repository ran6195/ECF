<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\ApiKey;
use Ecf\Models\Form;
use Ecf\Services\ApiSchemaService;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Support\FieldIcons;
use Ecf\Support\GoogleFonts;
use PHPUnit\Framework\TestCase;

final class ApiV1Test extends TestCase
{
    public function testStrictValidationAcceptsCompleteAiFormPayload(): void
    {
        $service = new FormDefinitionService();
        $payload = [
            'name' => 'Richiesta Demo AI',
            'description' => 'Generato da un agente AI.',
            'status' => 'draft',
            'success_message' => 'Grazie!',
            'allowed_origins' => ['https://esempio.it'],
            'style' => [
                'theme' => [
                    'primary' => '#2563eb',
                    'submitBg' => '#1d4ed8',
                    'googleFont' => 'Inter',
                    'maxWidth' => '640px',
                    'align' => 'center',
                ],
                'customCss' => '.ecf-btn { font-weight: 700; }',
            ],
            'notify_enabled' => true,
            'notify_recipients' => ['team@esempio.it'],
            'notify_cc' => ['manager@esempio.it'],
            'notify_bcc' => ['archivio@esempio.it'],
            'notify_from_name' => 'Team Demo',
            'notify_from_email' => 'noreply@esempio.it',
            'notify_reply_to_field' => 'email',
            'notify_body' => "Nuovo contatto da {nome}.\n\n{riepilogo}",
            'autoresponder_enabled' => true,
            'autoresponder_email_field' => 'email',
            'autoresponder_from_name' => 'Supporto Demo',
            'autoresponder_from_email' => 'conferme@esempio.it',
            'autoresponder_reply_to' => 'info@esempio.it',
            'autoresponder_subject' => 'Conferma ricezione',
            'autoresponder_body' => 'Ciao {{nome}}, abbiamo ricevuto la tua richiesta.',
            'fields' => [
                [
                    'key' => 'nome',
                    'label' => 'Nome',
                    'type' => 'text',
                    'required' => true,
                    'validation' => ['minLength' => 2, 'icon' => 'user'],
                ],
                [
                    'key' => 'email',
                    'label' => 'Email',
                    'type' => 'email',
                    'required' => true,
                    'validation' => ['icon' => 'mail'],
                ],
                [
                    'key' => 'piano',
                    'label' => 'Piano',
                    'type' => 'select',
                    'required' => true,
                    'options' => ['Base', 'Pro'],
                    'validation' => ['placeholder_label' => 'Scegli un piano'],
                ],
                [
                    'key' => 'slot',
                    'label' => 'Fascia oraria',
                    'type' => 'time_slot',
                    'validation' => ['start_time' => '09:00', 'end_time' => '17:00', 'step' => 30],
                ],
                [
                    'key' => 'privacy',
                    'label' => 'Accetto la privacy',
                    'type' => 'privacy_consent',
                    'required' => true,
                    'validation' => ['link_url' => 'https://esempio.it/privacy', 'link_text' => 'Privacy Policy'],
                ],
            ],
        ];

        $this->assertSame([], $service->validateStrict($payload));
    }

    public function testStrictValidationRejectsHallucinatedTypesIconsFontsAndUnknownKeys(): void
    {
        $service = new FormDefinitionService();
        $payload = [
            'name' => 'Test errori AI',
            'unknown_prop' => true,
            'style' => [
                'theme' => [
                    'googleFont' => 'FontInesistente123',
                    'maxWidth' => 'largissimo',
                    'align' => 'justify',
                    'nonExistentToken' => '#000',
                ],
            ],
            'fields' => [
                [
                    'key' => 'tel',
                    'label' => 'Telefono',
                    'type' => 'phone', // non esiste in FIELD_TYPES
                    'validation' => ['icon' => 'envelope', 'badRule' => 1],
                ],
                [
                    'key' => 'scelta',
                    'label' => 'Scelta',
                    'type' => 'select', // manca options
                ],
                [
                    'key' => 'privacy',
                    'label' => 'Privacy',
                    'type' => 'privacy_consent', // manca link_url
                ],
            ],
        ];

        $errors = $service->validateStrict($payload);

        $this->assertArrayHasKey('unknown_prop', $errors);
        $this->assertArrayHasKey('style.theme.googleFont', $errors);
        $this->assertArrayHasKey('style.theme.maxWidth', $errors);
        $this->assertArrayHasKey('style.theme.align', $errors);
        $this->assertArrayHasKey('style.theme.nonExistentToken', $errors);
        $this->assertArrayHasKey('fields.0.type', $errors);
        $this->assertArrayHasKey('fields.0.validation.icon', $errors);
        $this->assertArrayHasKey('fields.0.validation.badRule', $errors);
        $this->assertArrayHasKey('fields.1.options', $errors);
        $this->assertArrayHasKey('fields.2.validation.link_url', $errors);
    }

    public function testPatchMergePreservesOmittedPropertiesSecretsAndStyleTokens(): void
    {
        $existing = Support::makeForm(
            [
                ['id' => 10, 'key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
            ],
            [
                'id' => 42,
                'uuid' => '11111111-2222-4333-8444-555555555555',
                'name' => 'Originale',
                'status' => 'draft',
                'style' => [
                    'theme' => ['primary' => '#4f46e5', 'googleFont' => 'Roboto'],
                    'customCss' => '.ecf-form { padding: 12px; }',
                ],
                'recaptcha_enabled' => true,
                'recaptcha_site_key' => 'site-key-pub',
                'recaptcha_secret_key' => 'super-secret-recaptcha',
                'allowed_origins' => ['https://esempio.it'],
                'brevo_enabled' => true,
                'brevo_api_key' => 'xkeysib-secret-brevo',
                'brevo_list_id' => 7,
                'brevo_field_mapping' => ['EMAIL' => 'email'],
            ]
        );

        $service = new FormDefinitionService();
        $merged = $service->mergePatchPayload($existing, [
            'name' => 'Aggiornato da AI',
            'style' => [
                'theme' => ['primary' => '#059669'],
            ],
        ]);

        $this->assertSame([], $service->validateStrict($merged));
        $this->assertSame('Aggiornato da AI', $merged['name']);
        $this->assertSame('#059669', $merged['style']['theme']['primary']);
        $this->assertSame('Roboto', $merged['style']['theme']['googleFont']);
        $this->assertSame('.ecf-form { padding: 12px; }', $merged['style']['customCss']);
        $this->assertSame('super-secret-recaptcha', $merged['recaptcha_secret_key']);
        $this->assertSame('xkeysib-secret-brevo', $merged['brevo_api_key']);
        $this->assertCount(1, $merged['fields']);
    }

    public function testSerializeForApiMasksSecretsAndIncludesSnippet(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true]],
            [
                'uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
                'name' => 'Lead AI',
                'status' => 'draft',
                'recaptcha_enabled' => true,
                'recaptcha_site_key' => 'pub-key',
                'recaptcha_secret_key' => 'never-leak-me',
                'brevo_enabled' => true,
                'brevo_api_key' => 'xkeysib-never-leak',
                'brevo_list_id' => 3,
            ]
        );
        $form->id = 99;

        $data = (new FormDefinitionService())->serializeForApi($form, 'https://ecf.edysma.com/', true);

        $this->assertArrayNotHasKey('recaptcha_secret_key', $data);
        $this->assertArrayNotHasKey('brevo_api_key', $data);
        $this->assertTrue($data['has_recaptcha_secret']);
        $this->assertTrue($data['has_brevo_api_key']);
        $this->assertSame('https://ecf.edysma.com/embed.js', $data['embed_url']);
        $this->assertStringContainsString('data-ecf-form="aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee"', $data['embed_snippet']);
        $this->assertSame('https://ecf.edysma.com/#/forms/99', $data['admin_url']);
        $this->assertCount(1, $data['fields']);
    }

    public function testPreviewInMemoryRendersValidHtml(): void
    {
        $service = new FormDefinitionService();
        $payload = [
            'name' => 'Preview AI',
            'fields' => [
                ['key' => 'email', 'label' => 'La tua email', 'type' => 'email', 'required' => true, 'validation' => ['icon' => 'mail']],
            ],
        ];

        $this->assertSame([], $service->validateStrict($payload));
        $html = (new FormRenderer())->render($service->buildInMemoryForm($payload));

        $this->assertStringContainsString('La tua email', $html);
        $this->assertStringContainsString('ecf-input-icon', $html);
    }

    public function testSchemaAndOpenApiStayAlignedWithPhpConstants(): void
    {
        $svc = new ApiSchemaService();
        $schema = $svc->schema('https://ecf.edysma.com');
        $openApi = $svc->openApi('https://ecf.edysma.com');

        $this->assertSame(FormDefinitionService::FIELD_TYPES, array_keys($schema['field_types']));
        $this->assertSame(FieldIcons::names(), $schema['field_icons']);
        $this->assertSame(array_keys(GoogleFonts::FONTS), $schema['google_fonts']['all']);
        $this->assertSame(Form::THEME_DEFAULTS, $schema['theme']['defaults']);

        // L'esempio nello schema deve passare la validazione strict senza errori!
        $this->assertSame([], (new FormDefinitionService())->validateStrict($schema['example_create_payload']));

        $this->assertSame('3.1.0', $openApi['openapi']);
        $this->assertArrayHasKey('/api/v1/forms', $openApi['paths']);
        $this->assertArrayHasKey('/api/v1/forms/{identifier}', $openApi['paths']);
        $this->assertArrayHasKey('/api/v1/forms/preview', $openApi['paths']);
        $this->assertSame(
            FormDefinitionService::FIELD_TYPES,
            $openApi['components']['schemas']['FormFieldInput']['properties']['type']['enum']
        );
        // link_url accetta sia URL http(s) sia percorsi relativi: non deve avere format: "uri".
        $linkUrlSchema = $openApi['components']['schemas']['FormFieldInput']['properties']['validation']['properties']['link_url'];
        $this->assertArrayNotHasKey('format', $linkUrlSchema);
        $this->assertStringContainsString('/privacy.html', $linkUrlSchema['description']);
    }

    public function testApiKeyGenerationHashingScopesAndLifecycle(): void
    {
        $gen = ApiKey::generate();
        $this->assertStringStartsWith(ApiKey::PREFIX, $gen['plain']);
        $this->assertSame(strlen(ApiKey::PREFIX) + 48, strlen($gen['plain']));
        $this->assertSame(64, strlen($gen['hash']));
        $this->assertSame($gen['hash'], ApiKey::hashKey($gen['plain']));
        $this->assertSame(substr($gen['plain'], 0, 12), $gen['prefix']);

        $active = new ApiKey(['scopes' => ['forms:read', 'forms:write']]);
        $this->assertTrue($active->isActive());
        $this->assertTrue($active->hasScope('forms:read'));
        $this->assertFalse($active->hasScope('forms:publish'));

        $revoked = new ApiKey(['scopes' => ['forms:read'], 'revoked_at' => '2026-01-01 00:00:00']);
        $this->assertFalse($revoked->isActive());

        $expired = new ApiKey(['scopes' => ['forms:read'], 'expires_at' => '2020-01-01 00:00:00']);
        $this->assertFalse($expired->isActive());

        $this->assertSame(
            ['forms:read', 'forms:publish'],
            ApiKey::sanitizeScopes(['forms:read', 'invalid:scope', 'forms:publish', 'forms:read'])
        );
    }

    public function testPrivacyLinkUrlAcceptsHttpAndRelativePathsAndRejectsUnsafeInputs(): void
    {
        $accepted = [
            'https://esempio.it/privacy',
            'http://localhost:3000/privacy',
            '/privacy.html',
            '/it/privacy-policy#gdpr',
            '/it/privacy?lang=it#top',
            '/it/privacy?lang=it&v=2#top',
            'privacy.html',
            'legal/privacy.html',
        ];

        $service = new FormDefinitionService();
        foreach ($accepted as $url) {
            $this->assertSame($url, FormDefinitionService::normalizePrivacyLinkUrl($url), "Doveva accettare: {$url}");

            $payload = [
                'name' => 'Test Privacy',
                'fields' => [
                    [
                        'key' => 'privacy',
                        'label' => 'Accetto la',
                        'type' => 'privacy_consent',
                        'validation' => ['link_url' => $url, 'link_text' => 'Privacy Policy'],
                    ],
                ],
            ];
            $this->assertSame([], $service->validateStrict($payload), "validateStrict doveva accettare: {$url}");

            $html = (new FormRenderer())->render($service->buildInMemoryForm($payload));
            $expectedHref = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->assertStringContainsString(
                '<a href="' . $expectedHref . '" target="_blank" rel="noopener noreferrer">Privacy Policy</a>',
                $html
            );
        }

        $rejected = [
            '',
            '   ',
            '//evil.com/privacy',
            '///evil.com/privacy',
            'javascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            "java\tscript:alert(1)",
            "java\nscript:alert(1)",
            'data:text/html,test',
            'vbscript:msgbox(1)',
            'ftp://esempio.it/privacy',
            'file:///etc/passwd',
            '/privacy.html" onclick="alert(1)',
            "/privacy.html' onclick='alert(1)",
            '/privacy<script>',
            '/\\evil.com/privacy',
            '/privacy policy.html',
            "/privacy.html\n",
        ];

        foreach ($rejected as $bad) {
            $this->assertNull(FormDefinitionService::normalizePrivacyLinkUrl($bad), "Doveva rifiutare: {$bad}");

            $errors = $service->validateStrict([
                'name' => 'Test Privacy Bad',
                'fields' => [
                    [
                        'key' => 'privacy',
                        'label' => 'Privacy',
                        'type' => 'privacy_consent',
                        'validation' => ['link_url' => $bad],
                    ],
                ],
            ]);
            $this->assertArrayHasKey('fields.0.validation.link_url', $errors, "validateStrict doveva rifiutare: {$bad}");
        }
    }
}
