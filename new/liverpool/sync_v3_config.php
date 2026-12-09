<?php
declare(strict_types=1);

return array_replace(require dirname(__DIR__) . '/lib/sync_v3/defaults.php', array (
  'runner' => array (
    'admission_wait_ms' => 30000,
    'retry_seconds' => 60,
    'review_retry_seconds' => 300,
  ),
  'productive_enabled' => true,
  'project_id' => 2,
  'ghl_location_id' => '2cOAVW7auz2agTWyCnxF',
  'ghl_pipeline_id' => 'MTUZz0ZEQial6a52574i',
  'ghl_stage_field_id' => '9akn1HKwx4LzwwKING1w',
  'stage_map' => 
  array (
    16 => '763d9879-29b1-457e-ae0e-c2585c20e81a',
    244 => '3713faf6-1792-4ee7-b290-6c0b3fcf6672',
    246 => 'da93e96d-0f28-4a62-ab39-50db867b2992',
    354 => '1ceb73b4-aeaf-4bb6-a06f-d1fbd131cc78',
    17 => '82a14638-763f-4599-b393-5db59d3f6569',
    247 => '0bf260a7-cf47-4230-a749-549776c66cea',
  ),
  'terminal_map' => 
  array (
    19 => 'won',
    20 => 'lost',
    21 => 'abandoned',
  ),
  'owner_map' => 
  array (
    63 => 'wiEh4slRyJ4kcTrvmbaX',
    65 => 'PCmfjjFzA0M7T0FJeHJS',
    141 => 'rmnpri2YtCeVlkjwMKk8',
    142 => 'VFd98tdUzrwHPFw71bZW',
    233 => 'XJFKjmrZwSILCLAxIA3U',
    250 => 'iwaPSfVDJhUEZ91wkAGb',
    263 => 'sfjhuDtLVQBJHH7bS5FZ',
  ),
));
