<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Support\FileTypes;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Validazione autoritativa lato server: applica le regole definite in
 * form_fields al payload ricevuto. Ritorna i valori puliti e gli errori per campo.
 */
final class FormValidator
{
    /** @var array<string, string[]> */
    private array $errors = [];

    /** @var array<string, mixed> */
    private array $clean = [];

    /** @var array<string, array<int, array{file: UploadedFileInterface, type: string, name: string}>> */
    private array $acceptedFiles = [];

    private int $totalFileBytes = 0;

    /**
     * @param array<string, mixed> $input valori grezzi inviati dal client
     * @param array<string, mixed> $files file caricati (PSR-7 getUploadedFiles()), per chiave campo
     * @return bool true se valido
     */
    public function validate(Form $form, array $input, array $files = []): bool
    {
        $this->errors = [];
        $this->clean = [];
        $this->acceptedFiles = [];
        $this->totalFileBytes = 0;

        foreach ($form->fields as $field) {
            // Blocchi di presentazione (section): nessun valore da validare né salvare.
            if (!$field->isInput()) {
                continue;
            }
            if ($field->type === 'file') {
                // Il valore testuale eventualmente inviato per un campo file è
                // ignorato: conta solo ciò che arriva come upload reale.
                $this->validateFiles($field, $files[$field->key] ?? null);
                continue;
            }
            $this->validateField($field, $input[$field->key] ?? null);
        }

        $this->validateLinkedDates($form);

        return $this->errors === [];
    }

    /**
     * File accettati dalla validazione, pronti per FileStorage::prepare().
     * @return array<string, array<int, array{file: UploadedFileInterface, type: string, name: string}>>
     */
    public function acceptedFiles(): array
    {
        return $this->acceptedFiles;
    }

    /** @return array<string, string[]> */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Valori puliti (solo i campi definiti nel form): da salvare nel payload.
     * @return array<string, mixed>
     */
    public function clean(): array
    {
        return $this->clean;
    }

    private function validateField(FormField $field, mixed $raw): void
    {
        $key = $field->key;

        // I checkbox (e la checkbox privacy, sempre obbligatoria) possono arrivare
        // come array (selezione multipla) o bool.
        if (in_array($field->type, ['checkbox', 'privacy_consent'], true)) {
            $this->validateCheckbox($field, $raw);
            return;
        }

        $value = is_string($raw) ? trim($raw) : $raw;
        $isEmpty = $value === null || $value === '';

        // Hidden mai obbligatori, anche se salvati così in passato: l'errore
        // sarebbe invisibile e bloccherebbe l'invio senza via d'uscita.
        if ($field->required && $isEmpty && $field->type !== 'hidden') {
            $this->addError($key, sprintf('Il campo "%s" è obbligatorio.', $field->label));
            return;
        }

        if ($isEmpty) {
            // Campo facoltativo vuoto: salvo stringa vuota e non valido oltre.
            $this->clean[$key] = '';
            return;
        }

        $value = (string) $value;

        // Hidden automatici: valori arbitrari della pagina ospite (URL, referrer, UTM):
        // via i caratteri di controllo e lunghezza limitata, per non gonfiare il payload.
        if ($field->type === 'hidden' && !empty(($field->validation ?? [])['auto'])) {
            $value = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, FormField::AUTO_MAX_LENGTH);
        }

        switch ($field->type) {
            case 'email':
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $this->addError($key, sprintf('"%s" non è un indirizzo email valido.', $field->label));
                }
                break;

            case 'tel':
                // Formato libero ma plausibile: + solo in testa, separatori comuni,
                // da 6 a 15 cifre (limite E.164). Si salva così come digitato.
                $digits = (string) preg_replace('/\D+/', '', $value);
                if (preg_match('/^\+?[0-9 .\-\/()]+$/', $value) !== 1 || strlen($digits) < 6 || strlen($digits) > 15) {
                    $this->addError($key, sprintf('"%s" non è un numero di telefono valido.', $field->label));
                }
                break;

            case 'number':
                if (!is_numeric($value)) {
                    $this->addError($key, sprintf('"%s" deve essere un numero.', $field->label));
                } else {
                    $this->validateNumericRange($field, (float) $value);
                }
                break;

            case 'date':
                if (!$this->isValidDate($value)) {
                    $this->addError($key, sprintf('"%s" non è una data valida (YYYY-MM-DD).', $field->label));
                } else {
                    $this->validateDateConstraints($field, $value);
                }
                break;

            case 'select':
            case 'radio':
                if (!$this->isAllowedOption($field, $value)) {
                    $this->addError($key, sprintf('Valore non valido per "%s".', $field->label));
                }
                break;

            case 'time_slot':
                if (!$this->isAllowedTimeSlot($field, $value)) {
                    $this->addError($key, sprintf('Valore non valido per "%s".', $field->label));
                }
                break;
        }

        // Regole generiche da "validation".
        $this->validateConstraints($field, $value);

        $this->clean[$key] = $value;
    }

    /**
     * Campo "file": numero, dimensione e formato REALE (magic bytes) di ogni
     * file. Nel payload pulito finisce l'elenco dei nomi originali ripuliti,
     * così riepilogo email, CSV e lista submission funzionano senza modifiche.
     */
    private function validateFiles(FormField $field, mixed $raw): void
    {
        $key = $field->key;
        $rules = $field->validation ?? [];
        $label = $field->label;

        $list = [];
        foreach (is_array($raw) ? $raw : [$raw] as $item) {
            if ($item instanceof UploadedFileInterface && $item->getError() !== UPLOAD_ERR_NO_FILE) {
                $list[] = $item;
            }
        }

        if ($list === []) {
            if ($field->required) {
                $this->addError($key, sprintf('Il campo "%s" è obbligatorio: carica almeno un file.', $label));
                return;
            }
            $this->clean[$key] = [];
            return;
        }

        $maxFiles = FileTypes::maxFilesFor($rules);
        if (count($list) > $maxFiles) {
            $this->addError($key, sprintf('"%s": puoi caricare al massimo %d file.', $label, $maxFiles));
            return;
        }

        $accept = FileTypes::acceptFor($rules);
        $accepted = [];
        $names = [];

        foreach ($list as $file) {
            $name = FileTypes::sanitizeName((string) $file->getClientFilename());
            $error = $file->getError();

            if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                $this->addError($key, sprintf('"%s" supera la dimensione massima consentita.', $name));
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                $this->addError($key, sprintf('Caricamento di "%s" non riuscito. Riprova.', $name));
                continue;
            }

            $size = (int) $file->getSize();
            if ($size <= 0) {
                $this->addError($key, sprintf('"%s" è vuoto.', $name));
                continue;
            }
            if ($size > FileTypes::MAX_FILE_BYTES) {
                $this->addError($key, sprintf('"%s" supera i %s consentiti per file.', $name, FileTypes::humanSize(FileTypes::MAX_FILE_BYTES)));
                continue;
            }

            $path = (string) $file->getStream()->getMetadata('uri');
            $type = FileTypes::detect($path, $name, $accept);
            if ($type === null) {
                $this->addError($key, sprintf('"%s" non è in un formato ammesso (%s).', $name, FileTypes::labels($accept)));
                continue;
            }

            $this->totalFileBytes += $size;
            if ($this->totalFileBytes > FileTypes::MAX_TOTAL_BYTES) {
                $this->addError($key, sprintf('I file allegati superano in totale i %s consentiti.', FileTypes::humanSize(FileTypes::MAX_TOTAL_BYTES)));
                return;
            }

            $accepted[] = ['file' => $file, 'type' => $type, 'name' => $name];
            $names[] = $name;
        }

        if (isset($this->errors[$key])) {
            return;
        }

        $this->acceptedFiles[$key] = $accepted;
        $this->clean[$key] = $names;
    }

    private function validateCheckbox(FormField $field, mixed $raw): void
    {
        $values = [];

        if (is_array($raw)) {
            $values = array_map('strval', $raw);
        } elseif ($raw !== null && $raw !== '' && $raw !== false) {
            $values = [(string) $raw];
        }

        if ($field->required && $values === []) {
            $message = $field->type === 'privacy_consent'
                ? 'Devi accettare l\'informativa privacy per continuare.'
                : sprintf('Devi selezionare "%s".', $field->label);
            $this->addError($field->key, $message);
            return;
        }

        // Se ci sono opzioni definite, ogni valore deve appartenere alla lista.
        if (!empty($field->options)) {
            foreach ($values as $v) {
                if (!$this->isAllowedOption($field, $v)) {
                    $this->addError($field->key, sprintf('Valore non valido per "%s".', $field->label));
                    break;
                }
            }
        }

        $this->clean[$field->key] = $values;
    }

    private function validateNumericRange(FormField $field, float $value): void
    {
        $rules = $field->validation ?? [];

        if (isset($rules['min']) && $value < (float) $rules['min']) {
            $this->addError($field->key, sprintf('"%s" deve essere ≥ %s.', $field->label, $rules['min']));
        }
        if (isset($rules['max']) && $value > (float) $rules['max']) {
            $this->addError($field->key, sprintf('"%s" deve essere ≤ %s.', $field->label, $rules['max']));
        }
    }

    private function validateConstraints(FormField $field, string $value): void
    {
        $rules = $field->validation ?? [];

        if (isset($rules['maxLength']) && mb_strlen($value) > (int) $rules['maxLength']) {
            $this->addError($field->key, sprintf('"%s" supera i %d caratteri.', $field->label, (int) $rules['maxLength']));
        }

        if (isset($rules['minLength']) && mb_strlen($value) < (int) $rules['minLength']) {
            $this->addError($field->key, sprintf('"%s" deve avere almeno %d caratteri.', $field->label, (int) $rules['minLength']));
        }

        if (!empty($rules['regex'])) {
            // Il pattern è fornito dall'admin; lo deli­mito in modo sicuro.
            $pattern = '/' . str_replace('/', '\/', $rules['regex']) . '/u';
            if (@preg_match($pattern, $value) !== 1) {
                $this->addError($field->key, sprintf('"%s" non rispetta il formato richiesto.', $field->label));
            }
        }
    }

    private function isAllowedOption(FormField $field, string $value): bool
    {
        $options = $field->options ?? [];
        if ($options === []) {
            return true; // nessun vincolo definito
        }

        foreach ($options as $opt) {
            $optValue = is_array($opt) ? ($opt['value'] ?? null) : $opt;
            if ((string) $optValue === $value) {
                return true;
            }
        }

        return false;
    }

    private function validateDateConstraints(FormField $field, string $value): void
    {
        $rules = $field->validation ?? [];
        if (empty($rules['exclude_past']) && empty($rules['exclude_weekends'])) {
            return;
        }

        $date = \DateTime::createFromFormat('Y-m-d', $value);
        $date->setTime(0, 0, 0);

        if (!empty($rules['exclude_past']) && $date < new \DateTime('today')) {
            $this->addError($field->key, sprintf('"%s" non può essere una data passata.', $field->label));
        }

        // ISO-8601: 6 = sabato, 7 = domenica.
        if (!empty($rules['exclude_weekends']) && (int) $date->format('N') >= 6) {
            $this->addError($field->key, sprintf('"%s" non può cadere di sabato o domenica.', $field->label));
        }
    }

    /**
     * Date collegate (validation.min_field / max_field): es. "data arrivo" non
     * prima di "data partenza". Si confrontano solo valori già validi: se l'altra
     * data è vuota o errata il vincolo non si applica (ci pensa il suo required).
     * Le date ISO YYYY-MM-DD sono confrontabili come stringhe.
     */
    private function validateLinkedDates(Form $form): void
    {
        $labels = [];
        foreach ($form->fields as $field) {
            $labels[$field->key] = $field->label ?: $field->key;
        }

        foreach ($form->fields as $field) {
            $value = $this->clean[$field->key] ?? null;
            if ($field->type !== 'date' || !is_string($value) || $value === '' || isset($this->errors[$field->key])) {
                continue;
            }
            $rules = $field->validation ?? [];

            $minKey = $rules['min_field'] ?? null;
            $min = is_string($minKey) && $minKey !== $field->key ? ($this->clean[$minKey] ?? null) : null;
            if (is_string($min) && $this->isValidDate($min) && $value < $min) {
                $this->addError($field->key, sprintf('"%s" non può essere precedente a "%s".', $field->label, $labels[$minKey] ?? $minKey));
            }

            $maxKey = $rules['max_field'] ?? null;
            $max = is_string($maxKey) && $maxKey !== $field->key ? ($this->clean[$maxKey] ?? null) : null;
            if (is_string($max) && $this->isValidDate($max) && $value > $max) {
                $this->addError($field->key, sprintf('"%s" non può essere successiva a "%s".', $field->label, $labels[$maxKey] ?? $maxKey));
            }
        }
    }

    private function isAllowedTimeSlot(FormField $field, string $value): bool
    {
        $rules = $field->validation ?? [];
        $slots = TimeSlotGenerator::generate($rules['start_time'] ?? null, $rules['end_time'] ?? null, $rules['step'] ?? null);

        return in_array($value, $slots, true);
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTime::createFromFormat('Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private function addError(string $key, string $message): void
    {
        $this->errors[$key][] = $message;
    }
}
