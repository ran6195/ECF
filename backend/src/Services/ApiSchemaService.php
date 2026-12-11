<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\ApiKey;
use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Support\FieldIcons;
use Ecf\Support\FileTypes;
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
            'field_help' => [
                'property' => 'help',
                'description' => 'Testo di aiuto opzionale per ogni campo (tranne section e hidden): testo semplice, gli a capo diventano spazi, mostrato sotto il controllo (.ecf-field-help) e collegato con aria-describedby.',
                'max_length' => \Ecf\Models\FormField::HELP_MAX_LENGTH,
            ],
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
                    'validation' => ['min', 'max', 'exclude_past', 'exclude_weekends', 'min_field', 'max_field', 'icon'],
                    'linked_dates' => 'min_field / max_field = key di un altro campo date: questa data non può essere precedente (min_field) o successiva (max_field) a quella. Validato lato server; il picker si aggiorna di conseguenza. Le date sono salvate in ISO YYYY-MM-DD e mostrate come GG/MM/AAAA solo nelle email.',
                ],
                'hidden' => [
                    'description' => 'Campo nascosto (es. UTM o provenienza). placeholder = valore statico; validation.auto = compilazione automatica dalla pagina ospite (il valore statico resta come ripiego se la sorgente è vuota).',
                    'validation' => ['auto'],
                    'auto_sources' => [
                        'page_url' => 'URL completo della pagina che ospita il form',
                        'page_title' => 'Titolo (<title>) della pagina',
                        'referrer' => 'document.referrer (pagina di provenienza, se il browser la comunica)',
                        'utm_source' => 'Parametro utm_source dell\'URL corrente',
                        'utm_medium' => 'Parametro utm_medium dell\'URL corrente',
                        'utm_campaign' => 'Parametro utm_campaign dell\'URL corrente',
                        'utm_term' => 'Parametro utm_term dell\'URL corrente',
                        'utm_content' => 'Parametro utm_content dell\'URL corrente',
                        'gclid' => 'Click ID Google Ads dell\'URL corrente',
                        'fbclid' => 'Click ID Meta dell\'URL corrente',
                    ],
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
                'file' => [
                    'description' => 'Caricamento file. Il formato è verificato sul contenuto reale (non sull\'estensione); '
                        . 'le immagini vengono ridimensionate (lato lungo max ' . FileTypes::IMAGE_MAX_SIDE . ' px) e ricodificate senza metadati EXIF/GPS. '
                        . 'Nel payload della submission il valore è l\'array dei nomi dei file; i file stanno in submissions[].files con download_url firmato. '
                        . 'Non mappabile su Brevo.',
                    'validation' => [
                        'max_files (intero 1-' . FileTypes::MAX_FILES_PER_FIELD . ', default 1)',
                        'accept (array di formati, default ' . json_encode(FileTypes::DEFAULT_ACCEPT) . ')',
                    ],
                    'accept_values' => FileTypes::tokens(),
                    'limits' => [
                        'max_file_bytes' => FileTypes::MAX_FILE_BYTES,
                        'max_submission_bytes' => FileTypes::MAX_TOTAL_BYTES,
                        'email_attachments_max_bytes' => FileTypes::EMAIL_ATTACH_MAX_BYTES,
                    ],
                    'notes' => 'Con file fino a ' . FileTypes::humanSize(FileTypes::EMAIL_ATTACH_MAX_BYTES) . ' in totale la notifica email li allega, oltre invia link firmati validi 30 giorni. '
                        . 'Consigliato attivare reCAPTCHA sui form con campi file. Conservazione: proprietà di form file_retention_months (null = nessuna scadenza).',
                ],
                'section' => [
                    'description' => 'Blocco di sezione (non raccoglie dati): label = titolo (opzionale se c\'è content), content = testo descrittivo. '
                        . 'Raggruppa visivamente tutti i campi successivi fino alla sezione seguente (contenitore .ecf-section). '
                        . 'Escluso da payload, riepilogo email, CSV e Brevo; required/placeholder/options/validation vengono ignorati.',
                    'content_syntax' => 'Mini-markdown: **grassetto**, *corsivo* o _corsivo_, [testo](https://…) (anche mailto:, tel: o percorsi relativi), righe che iniziano con "- " = elenco, riga vuota = nuovo paragrafo. HTML non ammesso (viene mostrato come testo).',
                    'content_max_length' => \Ecf\Models\FormField::CONTENT_MAX_LENGTH,
                    'validation' => [],
                ],
                'tel' => [
                    'description' => 'Numero di telefono (<input type="tel">, tastierino numerico su mobile). Ammessi cifre, spazi, + iniziale, punti, trattini, barre e parentesi; da 6 a 15 cifre. Salvato così come digitato.',
                    'validation' => ['icon'],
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
                        'key' => 'sezione_contatti',
                        'label' => 'I tuoi dati',
                        'type' => 'section',
                        'content' => 'Ti ricontattiamo **entro 24 ore**. Leggi le [condizioni](https://esempio.it/condizioni).',
                    ],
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
                        'help' => 'Ti invieremo la conferma a questo indirizzo.',
                        'validation' => ['icon' => 'mail'],
                    ],
                    [
                        'key' => 'telefono',
                        'label' => 'Telefono',
                        'type' => 'tel',
                        'placeholder' => '+39 333 1234567',
                        'validation' => ['icon' => 'phone'],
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
                        'key' => 'data_inizio',
                        'label' => 'Disponibile dal',
                        'type' => 'date',
                        'validation' => ['exclude_past' => true],
                    ],
                    [
                        'key' => 'data_fine',
                        'label' => 'Disponibile fino al',
                        'type' => 'date',
                        'validation' => ['exclude_past' => true, 'min_field' => 'data_inizio'],
                    ],
                    [
                        'key' => 'allegati',
                        'label' => 'Foto o documenti (facoltativi)',
                        'type' => 'file',
                        'required' => false,
                        'validation' => ['max_files' => 3, 'accept' => ['jpg', 'png', 'pdf']],
                    ],
                    [
                        'key' => 'utm_source',
                        'label' => 'Sorgente campagna',
                        'type' => 'hidden',
                        'placeholder' => 'diretto',
                        'validation' => ['auto' => 'utm_source'],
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
                        'required' => ['type'],
                        'description' => 'label è obbligatoria per tutti i tipi tranne section (dove basta content).',
                        'properties' => [
                            'key' => ['type' => 'string', 'description' => 'Nome macchina univoco nel form (slug snake_case; se omesso viene generato).'],
                            'label' => ['type' => 'string', 'maxLength' => 190],
                            'type' => ['type' => 'string', 'enum' => FormDefinitionService::FIELD_TYPES],
                            'required' => ['type' => 'boolean', 'default' => false],
                            'placeholder' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'help' => ['type' => ['string', 'null'], 'maxLength' => \Ecf\Models\FormField::HELP_MAX_LENGTH, 'description' => 'Testo di aiuto (testo semplice, niente HTML) mostrato sotto il controllo con classe .ecf-field-help e collegato via aria-describedby. Non ammesso su section e hidden.'],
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
                                    'auto' => ['type' => 'string', 'enum' => FormField::AUTO_SOURCES, 'description' => 'Solo type=hidden: compila il valore dalla pagina ospite (URL, titolo, referrer, UTM, click ID).'],
                                    'min_field' => ['type' => 'string', 'description' => 'Solo type=date: key di un altro campo date; il valore non può essere precedente a quello di quel campo.'],
                                    'max_field' => ['type' => 'string', 'description' => 'Solo type=date: key di un altro campo date; il valore non può essere successivo a quello di quel campo.'],
                                    'placeholder_label' => ['type' => 'string'],
                                    'icon' => ['type' => 'string', 'enum' => FieldIcons::names()],
                                    'max_files' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FileTypes::MAX_FILES_PER_FIELD, 'description' => 'Solo type=file. Numero massimo di file (default 1).'],
                                    'accept' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => FileTypes::tokens()], 'description' => 'Solo type=file. Formati ammessi (default ' . implode(', ', FileTypes::DEFAULT_ACCEPT) . ').'],
                                ],
                            ],
                            'content' => ['type' => ['string', 'null'], 'maxLength' => \Ecf\Models\FormField::CONTENT_MAX_LENGTH, 'description' => 'Solo type=section: testo in mini-markdown (**grassetto**, *corsivo*, [link](url), elenchi "- ", paragrafi).'],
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
                            'project_id' => ['type' => ['integer', 'null'], 'description' => 'ID del progetto a cui associare il form (precompila allowed_origins e notify_recipients dai default del progetto se omessi).'],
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
                            'notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email'], 'description' => 'Destinatari in copia conoscenza (CC) per le notifiche.'],
                            'notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email'], 'description' => 'Destinatari in copia conoscenza nascosta (BCC) per le notifiche.'],
                            'notify_from_name' => ['type' => ['string', 'null'], 'maxLength' => 190, 'description' => 'Nome mittente personalizzato per le notifiche (fallback: MAIL_FROM_NAME).'],
                            'notify_from_email' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190, 'description' => 'Indirizzo email mittente personalizzato per le notifiche (deve essere autorizzato dal server SMTP; fallback: MAIL_FROM_ADDRESS).'],
                            'notify_subject' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'notify_reply_to_field' => ['type' => ['string', 'null']],
                            'notify_body' => ['type' => ['string', 'null'], 'description' => 'Corpo personalizzato opzionale (supporta {form_name}, {chiave_campo} e {riepilogo}). Se null/vuoto invia il riepilogo standard.'],
                            'autoresponder_enabled' => ['type' => 'boolean', 'default' => false],
                            'autoresponder_email_field' => ['type' => ['string', 'null']],
                            'autoresponder_from_name' => ['type' => ['string', 'null'], 'maxLength' => 190, 'description' => 'Nome mittente personalizzato per l\'autoresponder (fallback: MAIL_FROM_NAME).'],
                            'autoresponder_from_email' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190, 'description' => 'Indirizzo email mittente personalizzato per l\'autoresponder (deve essere autorizzato dal server SMTP; fallback: MAIL_FROM_ADDRESS).'],
                            'autoresponder_reply_to' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190, 'description' => 'Indirizzo Reply-To per le risposte degli utenti all\'autoresponder.'],
                            'autoresponder_subject' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'autoresponder_body' => ['type' => ['string', 'null']],
                            'spam_alert_enabled' => ['type' => 'boolean', 'default' => true, 'description' => 'Invia avviso email quando l\'honeypot supera la soglia di tentativi spam.'],
                            'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 5],
                            'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60],
                            'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60],
                            'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email'], 'description' => 'Opzionale: se vuoto invia a tutti i Super Admin attivi.'],
                            'file_retention_months' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 120, 'description' => 'Mesi di conservazione dei file caricati; oltre vengono eliminati (le submission restano). null = nessuna scadenza.'],
                            'fields' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FormFieldInput']],
                        ],
                    ],
                    'FormPatchRequest' => [
                        'type' => 'object',
                        'description' => 'Stesse proprietà di FormCreateRequest, tutte opzionali. style.theme viene fuso con i token esistenti; fields sostituisce l\'elenco campi solo se presente.',
                        'properties' => [
                            'project_id' => ['type' => ['integer', 'null'], 'description' => 'ID del progetto a cui associare il form (precompila allowed_origins e notify_recipients dai default del progetto se omessi).'],
                            'name' => ['type' => 'string', 'maxLength' => 190],
                            'description' => ['type' => ['string', 'null']],
                            'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES],
                            'success_message' => ['type' => ['string', 'null']],
                            'redirect_url' => ['type' => ['string', 'null']],
                            'allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'style' => ['$ref' => '#/components/schemas/FormStyleInput'],
                            'notify_enabled' => ['type' => 'boolean'],
                            'notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'notify_from_name' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'notify_from_email' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190],
                            'notify_subject' => ['type' => ['string', 'null']],
                            'notify_reply_to_field' => ['type' => ['string', 'null']],
                            'notify_body' => ['type' => ['string', 'null']],
                            'autoresponder_enabled' => ['type' => 'boolean'],
                            'autoresponder_email_field' => ['type' => ['string', 'null']],
                            'autoresponder_from_name' => ['type' => ['string', 'null'], 'maxLength' => 190],
                            'autoresponder_from_email' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190],
                            'autoresponder_reply_to' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 190],
                            'autoresponder_subject' => ['type' => ['string', 'null']],
                            'autoresponder_body' => ['type' => ['string', 'null']],
                            'spam_alert_enabled' => ['type' => 'boolean'],
                            'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                            'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                            'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                            'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'email']],
                            'file_retention_months' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 120, 'description' => 'Mesi di conservazione dei file caricati; oltre vengono eliminati (le submission restano). null = nessuna scadenza.'],
                            'fields' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FormFieldInput']],
                        ],
                    ],
                ],
            ],
        ];
    }
}
