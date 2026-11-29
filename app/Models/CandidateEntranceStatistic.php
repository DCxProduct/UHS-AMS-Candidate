<?php

namespace App\Models;

use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;

class CandidateEntranceStatistic extends CustomFormEntry
{
    protected $table = 'candidate_entrance_statistics';

    public function save(array $options = [])
    {
        $table = $this->getTable();
        $this->setTable('custom_form_entries');

        try {
            // Preserve application validation, frozen snapshots, and workflow events.
            return parent::save($options);
        } finally {
            $this->setTable($table);
        }
    }
}
