<?php

return [
    'navigation_label' => 'UHS Student Accounts',
    'resource_label' => 'UHS Student Account',
    'resource_plural_label' => 'UHS Student Accounts',
    'search' => 'Search',
    'sections' => [
        'account_information' => 'UHS Student Account Information',
    ],
    'fields' => [
        'row_number' => 'No',
        'student_id' => 'Student ID',
        'email' => 'Email Address',
        'phone' => 'Phone Number',
        'first_name_latin' => 'First Name (Latin)',
        'last_name_latin' => 'Last Name (Latin)',
        'is_active' => 'Active Account',
        'created_at' => 'Created At',
        'updated_at' => 'Updated At',
    ],
    'actions' => [
        'view' => 'View',
        'edit' => 'Edit',
        'activate' => 'Activate Account',
        'deactivate' => 'Deactivate Account',
        'delete' => 'Delete',
        'actions' => 'Actions',
    ],
    'filters' => [
        'all' => 'All',
        'active' => 'Active',
        'inactive' => 'Inactive',
    ],
    'notifications' => [
        'activated' => 'Account activated successfully.',
        'deactivated' => 'Account deactivated successfully.',
        'restore_before_activation' => 'Archived accounts cannot be activated.',
        'deletion_blocked' => 'Student accounts cannot be deleted. Deactivate the account to preserve its Student ID and history.',
    ],
];
