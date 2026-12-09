<?php
declare (strict_types = 1);

return array_replace(require dirname(__DIR__) . '/lib/sync_v3/defaults.php', [
    'runner'             => [
        'admission_wait_ms'    => 30000,
        'retry_seconds'        => 60,
        'review_retry_seconds' => 300,
    ],
    'productive_enabled' => true,
    'project_id'         => 1,
    'ghl_location_id'    => '2cOAVW7auz2agTWyCnxF',
    'ghl_pipeline_id'    => 'RoLbh8p7EVEykLlVL2IB',
    'ghl_stage_field_id' => '9akn1HKwx4LzwwKING1w',
    'stage_map'          => [
        1   => 'a8bfe726-c88c-4a2d-8adc-629f8479d1e2',
        241 => '7375a68e-7b09-4c26-8053-6e6ed746dc18',
        242 => '1f6d2e65-a41c-40c5-b2d2-8dd58fdabb3f',
        351 => '91b69ed5-46bc-4f1b-ac27-6a4abd17e0d6',
        2   => '9497216f-5867-43f8-aafe-0c8e7b0596f5',
        243 => 'f86da8db-8e49-42a4-b4ac-291257270acb',
    ],

    'terminal_map'       => [
        4 => 'won',
        5 => 'lost',
        6 => 'abandoned'],

    'owner_map'          => [
        63  => 'wiEh4slRyJ4kcTrvmbaX', // Juan Arceo
        65  => 'PCmfjjFzA0M7T0FJeHJS', // Raúl Santiago
        141 => 'rmnpri2YtCeVlkjwMKk8', // Denisse Jalife
        142 => 'VFd98tdUzrwHPFw71bZW', // Sofía Santos
        233 => 'XJFKjmrZwSILCLAxIA3U', // Diana González
        250 => 'iwaPSfVDJhUEZ91wkAGb', // Joaquín Gómez Londero
        263 => 'sfjhuDtLVQBJHH7bS5FZ', // María Herrera
    ],
]);
