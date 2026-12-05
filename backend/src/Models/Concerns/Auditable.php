<?php

declare(strict_types=1);

namespace Ecf\Models\Concerns;

use Ecf\Services\Auditor;

/**
 * Trait riutilizzabile per registrare automaticamente creazione, modifica
 * (campo per campo, prima/dopo) ed eliminazione dei modelli Eloquent senza
 * dipendere da illuminate/events.
 *
 * I modelli che usano questo trait possono sovrascrivere:
 * - auditType(): string           (es. 'form', 'user')
 * - auditLabel(): ?string         (testo leggibile che sopravvive all'eliminazione)
 * - auditFormId(): ?int           (contesto form_id, se pertinente)
 * - auditExcludedFields(): array  (campi aggiuntivi esclusi dal diff oltre a created_at/updated_at)
 */
trait Auditable
{
    public function save(array $options = []): bool
    {
        $auditor = Auditor::instance();
        if ($auditor->isPaused()) {
            return parent::save($options);
        }

        $wasNew = !$this->exists;
        $dirtyKeys = array_keys($this->getDirty());

        $oldValues = [];
        $newValues = [];
        if (!$wasNew && $dirtyKeys !== []) {
            foreach ($dirtyKeys as $key) {
                $oldValues[$key] = $this->getOriginal($key);
                $newValues[$key] = $this->getAttribute($key);
            }
        }

        $saved = parent::save($options);

        if ($saved) {
            if ($wasNew) {
                $createdValues = [];
                foreach (array_keys($this->getAttributes()) as $key) {
                    $createdValues[$key] = $this->getAttribute($key);
                }
                $auditor->modelChanged($this, 'created', [], $createdValues);
            } elseif ($dirtyKeys !== []) {
                $auditor->modelChanged($this, 'updated', $oldValues, $newValues);
            }
        }

        return $saved;
    }

    public function delete(): ?bool
    {
        $auditor = Auditor::instance();
        if ($auditor->isPaused() || !$this->exists) {
            return parent::delete();
        }

        $oldValues = [];
        foreach (array_keys($this->getAttributes()) as $key) {
            $oldValues[$key] = $this->getAttribute($key);
        }

        $deleted = parent::delete();

        if ($deleted) {
            $auditor->modelChanged($this, 'deleted', $oldValues, []);
        }

        return $deleted;
    }

    public function auditType(): string
    {
        return strtolower((new \ReflectionClass($this))->getShortName());
    }

    public function auditLabel(): ?string
    {
        return null;
    }

    public function auditFormId(): ?int
    {
        return null;
    }

    /** @return string[] */
    public function auditExcludedFields(): array
    {
        return [];
    }
}
