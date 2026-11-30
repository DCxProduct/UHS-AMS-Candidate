<?php

return [
    'navigation_label' => 'បញ្ជីគណនីសិស្ស UHS',
    'resource_label' => 'បញ្ជីគណនីសិស្ស UHS',
    'resource_plural_label' => 'បញ្ជីគណនីសិស្ស UHS',
    'search' => 'ស្វែងរក',
    'sections' => [
        'account_information' => 'ព័ត៌មានគណនីសិស្ស UHS',
    ],
    'fields' => [
        'row_number' => 'ល.រ',
        'student_id' => 'លេខសម្គាល់សិស្ស',
        'email' => 'អ៊ីមែល',
        'phone' => 'លេខទូរស័ព្ទ',
        'first_name_latin' => 'នាមត្រកូល (ឡាតាំង)',
        'last_name_latin' => 'នាមខ្លួន (ឡាតាំង)',
        'is_active' => 'គណនីសកម្ម',
        'created_at' => 'បានបង្កើតនៅ',
        'updated_at' => 'បានកែប្រែនៅ',
    ],
    'actions' => [
        'view' => 'មើល',
        'edit' => 'កែប្រែ',
        'activate' => 'បើកគណនី',
        'deactivate' => 'បិទគណនី',
        'delete' => 'លុប',
        'actions' => 'សកម្មភាព',
    ],
    'filters' => [
        'all' => 'ទាំងអស់',
        'active' => 'សកម្ម',
        'inactive' => 'អសកម្ម',
    ],
    'notifications' => [
        'activated' => 'បានបើកគណនីដោយជោគជ័យ។',
        'deactivated' => 'បានបិទគណនីដោយជោគជ័យ។',
        'restore_before_activation' => 'មិនអាចបើកគណនីដែលបានទុកក្នុងបណ្ណសារបានទេ។',
        'deletion_blocked' => 'មិនអាចលុបគណនីសិស្សបានទេ។ សូមបិទគណនី ដើម្បីរក្សា Student ID និងប្រវត្តិចាស់។',
    ],
];
