<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\ApiKey;
use Ecf\Models\Form;
use Ecf\Support\FieldIcons;
use Ecf\Support\GoogleFonts;

/**
 * Genera dinamicamente lo schema compatto (/api/v1/schema) e la specifica
 * OpenAPI 3.1 (/api/v1/openapi.json) direttamente dalle costanti PHP del progetto,
 * così documentazione e validazione restano sempre allineate.
 */
final class ApiSchemaService
{
    public const API_VERSION = '1.0.0';

    /**
     * Schema compatto ottimizzato per il contesto di un agente AI:
     * descrive tipi campo, regole di validazione per tipo, icone, font,
     * token di tema, scope e un esempio pronto di creazione form.
     *
     * @return array<string, mixed>
     */
    public function schema(string $appUrl): array
    {
        $base = rtrim($appUrl, '/');

        return [
            'api_version' => self::API_VERSION,
            'base_url' => $base . '/api/v1',
            'openapi_url' => $base . '/api/v1/openapi.json',
            'authentication' => [
                'type' => 'API Key',
                'headers' => ['Authorization: Bearer ecf_...', 'X-API-Key: ecf_...'],
                'scopes' => ApiKey::SCOPES,
            ],
            'statuses' => FormDefinitionService::STATUSES,
            'field_types' => [
                'text' => [
                    'description' => 'Campo di testo su riga singola.',
                    'validation' => ['minLength', 'maxLength', 'regex', 'icon'],
                ],
                'email' => [
                    'description' => 'Indirizzo email (validato lato server; usabile per Reply-To, autoresponder e Brevo).',
                    'validation' => ['maxLength', 'icon'],
                ],
                'textarea' => [
                    'description' => 'Campo di testo multilinea.',
                    'validation' => ['minLength', 'maxLength', 'icon'],
                ],
                'number' => [
                    'description' => 'Valore numerico.',
                    'validation' => ['min', 'max', 'icon'],
                ],
                'select' => [
                    'description' => 'Menu a tendina a scelta singola.',
                    'requires_options' => true,
                    'validation' => ['placeholder_label', 'icon'],
                ],
                'radio' => [
                    'description' => 'Scelta singola tramite pulsanti radio.',
                    'requires_options' => true,
                    'validation' => [],
                ],
                'checkbox' => [
                    'description' => 'Scelta multipla (o singolo flag se ha una sola opzione).',
                    'requires_options' => true,
                    'validation' => [],
                ],
                'date' => [
                    'description' => 'Selettore data (YYYY-MM-DD).',
                    'validation' => ['min', 'max', 'exclude_past', 'exclude_weekends', 'icon'],
                ],
                'hidden' => [
                    'description' => 'Campo nascosto (es. UTM o provenienza).',
                    'validation' => [],
                ],
                'privacy_consent' => [
                    'description' => 'Checkbox consenso privacy (sempre obbligatoria lato server).',
                    'required_forced' => true,
                    'validation' => [
                        'link_url (obbligatorio: URL http(s) oppure percorso relativo al sito ospite, es. /privacy.html)',
                        'link_text',
                    ],
                ],
                'time_slot' => [
                    'description' => 'Select di fasce orarie generate automaticamente tra start_time ed end_time.',
                    'validation' => ['start_time', 'end_time', 'step', 'placeholder_label', 'icon'],
                    'defaults' => ['start_time' => '09:00', 'end_time' => '18:00', 'step' => 60],
                ],
            ],
            'field_icons' => FieldIcons::names(),
            'theme' => [
                'defaults' => Form::THEME_DEFAULTS,
                'extra_tokens' => [
                    'submitBg' => 'Colore sfondo bottone submit (se omesso segue primary).',
                    'googleFont' => 'Nome esatto di un font in google_fonts.all.',
                ],
                'align_values' => ['left', 'center', 'right'],
                'max_width_format' => 'Numero seguito da px o % (es. 720px, 100%) oppure "none".',
            ],
            'google_fonts' => [
                'popular' => GoogleFonts::POPULAR,
                'all' => array_keys(GoogleFonts::FONTS),
            ],
            'example_create_payload' => [
                'name' => 'Richiesta consulenza',
                'description' => 'Compila il modulo per essere ricontattato.',
                'status' => 'draft',
                'success_message' => 'Grazie! Ti risponderemo entro 24 ore.',
                'style' => [
                    'theme' => [
                        'primary' => '#2563eb',
                        'googleFont' => 'Inter',
                        'submitLabel' => 'Invia richiesta',
                        'maxWidth' => '640px',
                    ],
                ],
                'fields' => [
                    [
                        'key' => 'nome',
                        'label' => 'Nome e cognome',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'Mario Rossi',
                        'validation' => ['icon' => 'user'],
                    ],
                    [
                        'key' => 'email',
                        'label' => 'Email',
                        'type' => 'email',
                        'required' => true,
                        'placeholder' => 'mario@esempio.it',
                        'validation' => ['icon' => 'mail'],
                    ],
                    [
                        'key' => 'servizio',
                        'label' => 'Servizio di interesse',
                        'type' => 'select',
                        'required' => true,
                        'options' => ['Sito web', 'E-commerce', 'Consulenza SEO'],
                        'validation' => ['placeholder_label' => 'Seleziona un servizio...'],
                    ],
                    [
                        'key' => 'privacy',
                        'label' => 'Accetto l\'informativa sulla privacy',
                        'type' => 'privacy_consent',
                        'required' => true,
                        'validation' => [
                            'link_url' => 'https://esempio.it/privacy',
                            'link_text' => 'Leggi l\'informativa',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Specifica OpenAPI 3.1.0 completa per gli endpoint /api/v1/*.
     *
     * @return array<string, mixed>
     */
    public function openApi(string $appUrl): array
    {
        $base = rtrim($appUrl, '/');
        $themeProps = [];
        foreach (Form::THEME_DEFAULTS as $k => $default) {
            $prop = ['type' => 'string', 'default' => $default];
            if ($k === 'align') {
                $prop['enum'] = ['left', 'center', 'right'];
            }
            $themeProps[$k] = $prop;
        }
        $themeProps['submitBg'] = ['type' => 'string', 'description' => 'Colore sfondo bottone submit (opzionale; se omesso segue primary).'];
        $themeProps['googleFont'] = ['type' => 'string', 'enum' => array_keys(GoogleFonts::FONTS)];

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'ECF — Edysma Centralized Forms API',
                'version' => self::API_VERSION,
                'description' => 'API RESTful per creare, aggiornare, validare e gestire form centralizzati ECF (pensata per agenti AI e automazioni).',
            ],
            'servers' => [
                ['url' => $base, 'description' => 'Server corrente'],
            ],
            'security' => [
                ['BearerApiKey' => []],
                ['HeaderApiKey' => []],
            ],
            'paths' => [
                '/api/v1/schema' => [
                    'get' => [
                        'operationId' => 'getSchema',
                        'summary' => 'Restituisce lo schema compatto di campi, icone, font e token di tema supportati',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'Schema JSON compatto'],
                        ],
                    ],
                ],
                '/api/v1/openapi.json' => [
                    'get' => [
                        'operationId' => 'getOpenApiSpec',
                        'summary' => 'Restituisce questa specifica OpenAPI 3.1',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'Documento OpenAPI 3.1'],
                        ],
                    ],
                ],
                '/api/v1/forms' => [
                    'get' => [
                        'operationId' => 'listForms',
                        'summary' => 'Elenca i form esistenti (scope: forms:read)',
                        'parameters' => [
                            ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES]],
                            ['name' => 'q', 'in' => 'query', 'description' => 'Filtro testuale su nome o descrizione', 'schema' => ['type' => 'string']],
                            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25]],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Lista paginata di form'],
                            '401' => ['description' => 'API key mancante o non valida'],
                            '403' => ['description' => 'Scope forms:read mancante'],
                        ],
                    ],
                    'post' => [
                        'operationId' => 'createForm',
                        'summary' => 'Crea un nuovo form con campi, stile e integrazioni (scope: forms:write; forms:publish se status != draft)',
                        'parameters' => [
                            [
                                'name' => 'Idempotency-Key',
                                'in' => 'header',
                                'required' => false,
                                'description' => 'Chiave opzionale (max 128 char) per rendere sicuri i retry automatici.',
                                'schema' => ['type' => 'string', 'maxLength' => 128],
                            ],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/FormCreateRequest'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Form creato con embed_snippet e admin_url'],
                            '200' => ['description' => 'Risposta idempotente da una precedente creazione con la stessa Idempotency-Key'],
                            '403' => ['description' => 'Scope insufficiente (es. status=active senza forms:publish)'],
                            '409' => ['description' => 'Idempotency-Key già usata con payload diverso'],
                            '422' => ['description' => 'Errori di validazione dettagliati per campo'],
                        ],
                    ],
                ],
                '/api/v1/forms/preview' => [
                    'post' => [
                        'operationId' => 'previewForm',
                        'summary' => 'Valida (strict) e genera l\'HTML renderizzato senza salvare (dry-run, scope: forms:read)',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/FormCreateRequest'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Payload valido + HTML renderizzato'],
                            '422' => ['description' => 'Errori di validazione'],
                        ],
                    ],
                ],
                '/api/v1/forms/{identifier}' => [
                    'get' => [
                        'operationId' => 'getForm',
                        'summary' => 'Dettaglio completo del form cercato per ID numerico o UUID (scope: forms:read)',
                        'parameters' => [
                            ['name' => 'identifier', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Dettaglio form con campi e embed_snippet'],
                            '404' => ['description' => 'Form non trovato'],
                        ],
                    ],
                    'patch' => [
                        'operationId' => 'patchForm',
                        'summary' => 'Aggiornamento parziale del form (solo le proprietà inviate vengono modificate; scope: forms:write)',
                        'parameters' => [
                            ['name' => 'identifier', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/FormPatchRequest'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Form aggiornato'],
                            '403' => ['description' => 'Scope insufficiente'],
                            '404' => ['description' => 'Form non trovato'],
                            '422' => ['description' => 'Errori di validazione'],
                        ],
                    ],
                    'delete' => [
                        'operationId' => 'deleteForm',
                        'summary' => 'Elimina definitivamente un form e le sue submission (scope: forms:delete)',
                        'parameters' => [
                            ['name' => 'identifier', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Form eliminato'],
                            '403' => ['description' => 'Scope forms:delete mancante'],
                            '404' => ['description' => 'Form non trovato'],
                        ],
                    ],
                ],
                '/api/v1/forms/{identifier}/duplicate' => [
                    'post' => [
                        'operationId' => 'duplicateForm',
                        'summary' => 'Duplica un form esistente come nuovo form in bozza (scope: forms:write)',
                        'parameters' => [
                            ['name' => 'identifier', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'required' => false,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'name' => ['type' => 'string', 'description' => 'Nome opzionale del nuovo form (default: "<originale> (copia)").'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Form duplicato in stato draft'],
                            '404' => ['description' => 'Form non trovato'],
                        ],
                    ],
                ],
                '/api/v1/forms/{identifier}/submissions' => [
                    'get' => [
                        'operationId' => 'listFormSubmissions',
                        'summary' => 'Elenca le submission paginabili di un form (scope: submissions:read)',
                        'parameters' => [
                            ['name' => 'identifier', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20]],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Lista paginata di submission'],
                            '403' => ['description' => 'Scope submissions:read mancante'],
                            '404' => ['description' => 'Form non trovato'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerApiKey' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Chiave API generata dall\'admin ECF (es. `ecf_...`).',
                    ],
                    'HeaderApiKey' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Key',
                        'description' => 'Alternativa all\'header Authorization: Bearer.',
                    ],
                ],
                'schemas' => [
                    'FormFieldInput' => [
                        'type' => 'object',
                        'required' => ['label', 'type'],
                        'properties' => [
                            'key' => ['type' => 'string', 'description' => 'Nome macchina univoco nel form (slug snake_case; se omesso viene generato).'],
                            'label' => ['type' => 'string', 'maxLength' => 190],
                            'type' => ['type' => 'string', 'enum' => FormDefinitionService::FIELD_TYPES],
                            'required' => ['type' => 'boolean', 'default' => false],
                            'placeholder' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'options' => [
                                'type' => ['array', 'null'],
                                'description' => 'Obbligatorio per select, radio e checkbox. Accetta stringhe o oggetti {value, label}.',
                                'items' => [
                                    'oneOf' => [
                                        ['type' => 'string'],
                                        [
                                            'type' => 'object',
                                            'properties' => [
                                                'value' => ['type' => 'string'],
                                                'label' => ['type' => 'string'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'validation' => [
                                'type' => ['object', 'null'],
                                'properties' => [
                                    'min' => ['type' => ['number', 'string']],
                                    'max' => ['type' => ['number', 'string']],
                                    'minLength' => ['type' => 'integer'],
                                    'maxLength' => ['type' => 'integer'],
                                    'regex' => ['type' => 'string'],
                                    'link_url' => [
                                        'type' => 'string',
                                        'description' => 'Obbligatorio per privacy_consent. Accetta URL assoluti http(s) oppure percorsi relativi al sito ospite (es. /privacy.html, /it/privacy?lang=it#top, privacy.html). Blocca protocol-relative (//) e schemi non HTTP.',
                                    ],
                                    'link_text' => ['type' => 'string'],
                                    'start_time' => ['type' => 'string', 'pattern' => '^([01]\\d|2[0-3]):[0-5]\\d$'],
                                    'end_time' => ['type' => 'string', 'pattern' => '^([01]\\d|2[0-3]):[0-5]\\d$'],
                                    'step' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 720],
                                    'exclude_past' => ['type' => 'boolean'],
                                    'exclude_weekends' => ['type' => 'boolean'],
                                    'placeholder_label' => ['type' => 'string'],
                                    'icon' => ['type' => 'string', 'enum' => FieldIcons::names()],
                                ],
                            ],
                            'sort_order' => ['type' => 'integer'],
                        ],
                    ],
                    'FormStyleInput' => [
                        'type' => ['object', 'null'],
                        'properties' => [
                            'theme' => ['type' => 'object', 'properties' => $themeProps],
                            'customCss' => ['type' => 'string', 'maxLength' => 20000],
                        ],
                    ],
                    'FormCreateRequest' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'maxLength' => 190],
                            'description' => ['type' => ['string', 'null']],
                            'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES, 'default' => 'draft'],
                            'success_message' => ['type' => ['string', 'null'], 'maxLength' => 255],
                            'redirect_url' => ['type' => ['string', 'null'], 'format' => 'uri'],
                            'allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'uri']],
                            'style' => ['$ref' => '#/components/schemas/FormStyleInput'],
                            'recaptcha_enabled' => ['type' => 'boolean', 'default' => false],
                            'recaptcha_site_key' => ['type' => ['string', 'null']],
                            'recaptcha_secret_key' => ['type' => ['string', 'null']],
                            'brevo_enabled' => ['type' => 'boolean', 'default' => false],
                            'brevo_api_key' => ['type' => ['string', 'null']],
                            'brevo_list_id' => ['type' => ['integer', 'null']],
                            'brevo_field_mapping' => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string']],
                            'notify_enabled' => ['type' => 'boolean', 'default' => false],
                            'notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'notify_subject' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'notify_reply_to_field' => ['type' => ['string', 'null']],
                            'autoresponder_enabled' => ['type' => 'boolean', 'default' => false],
                            'autoresponder_email_field' => ['type' => ['string', 'null']],
                            'autoresponder_subject' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'autoresponder_body' => ['type' => ['string', 'null']],
                            'spam_alert_enabled' => ['type' => 'boolean', 'default' => true, 'description' => 'Invia avviso email quando l\'honeypot supera la soglia di tentativi spam.'],
                            'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 5],
                            'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60],
                            'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60],
                            'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email'], 'description' => 'Opzionale: se vuoto invia a tutti i Super Admin attivi.'],
                            'fields' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FormFieldInput']],
                        ],
                    ],
                    'FormPatchRequest' => [
                        'type' => 'object',
                        'description' => 'Stesse proprietà di FormCreateRequest, tutte opzionali. style.theme viene fuso con i token esistenti; fields sostituisce l\'elenco campi solo se presente.',
                        'properties' => [
                            'name' => ['type' => 'string', 'maxLength' => 190],
                            'description' => ['type' => ['string', 'null']],
                            'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES],
                            'success_message' => ['type' => ['string', 'null']],
                            'redirect_url' => ['type' => ['string', 'null']],
                            'allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'style' => ['$ref' => '#/components/schemas/FormStyleInput'],
                            'notify_enabled' => ['type' => 'boolean'],
                            'notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'notify_subject' => ['type' => ['string', 'null']],
                            'notify_reply_to_field' => ['type' => ['string', 'null']],
                            'autoresponder_enabled' => ['type' => 'boolean'],
                            'autoresponder_email_field' => ['type' => ['string', 'null']],
                            'autoresponder_subject' => ['type' => ['string', 'null']],
                            'autoresponder_body' => ['type' => ['string', 'null']],
                            'spam_alert_enabled' => ['type' => 'boolean'],
                            'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                            'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                            'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                            'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'fields' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FormFieldInput']],
                        ],
                    ],
                ],
            ],
        ];
    }
}
