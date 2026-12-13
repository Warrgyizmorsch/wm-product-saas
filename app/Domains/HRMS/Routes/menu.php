<?php

// Organization sidebar entry (temporary location until migrated to the unified Company, Clients & Vendors tab).

return [
    [
        'section' => 'hrms',
        'order' => 10,
        'label' => 'Org Structure',
        'icon' => 'feather-settings',
        'route' => 'hrms.org.index',
        'permission' => ['hrms.org.manage', 'hr.settings.manage'],
    ],
];
