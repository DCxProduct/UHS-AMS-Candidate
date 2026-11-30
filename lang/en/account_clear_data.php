<?php

return [
    'confirm' => 'Clear the selected accounts? If no rows are selected, this applies to all accounts matching the current search and filters.',
    'mode' => 'Deletion type',
    'soft' => 'Soft Delete',
    'hard' => 'Hard Delete',
    'soft_help' => 'Hide accounts and prevent login. Keep their data so they can be restored.',
    'hard_help' => 'Permanently remove accounts and their login access. This cannot be undone. Existing application and payment records are retained, but their account references are removed.',
    'status' => 'Account status',
    'current' => 'Current accounts',
    'deleted' => 'Soft-deleted accounts',
    'all' => 'All accounts',
    'restore' => 'Restore',
    'restore_students_help' => 'Restore the selected soft-deleted accounts. Restored UHS student accounts remain inactive until activated.',
    'cleared' => ':count account(s) cleared.',
    'restored' => ':count account(s) restored.',
];
