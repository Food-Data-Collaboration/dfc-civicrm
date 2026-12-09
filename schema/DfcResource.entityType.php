<?php

declare(strict_types=1);

/**
 * Extension-owned raw JSON-LD DFC resource storage.
 *
 * This table stores verified DFC nodes without discarding predicates because
 * CiviCRM/LWA has no native field for them. It does not own LWA data, map
 * product/order, silently merge, or provide conflict resolution. A persistence
 * adapter must separately project verified LWA fields and create/update rows.
 *
 * Table: civicrm_dfc_resource
 * DAO:   CRM_Dfc_DAO_DfcResource
 * APIv4: Civi\Api4\DfcResource
 */
return [
  'name' => 'DfcResource',
  'table' => 'civicrm_dfc_resource',
  'class' => 'CRM_Dfc_DAO_DfcResource',

  'getInfo' => fn() => [
    'title' => ts('DFC Resource', ['domain' => 'dfc_civicrm']),
    'title_plural' => ts('DFC Resources', ['domain' => 'dfc_civicrm']),
    'description' => ts('Raw conforming JSON-LD DFC resource + GeoJSON node storage.', ['domain' => 'dfc_civicrm']),
    'log' => TRUE,
    'icon' => 'crm-i fa-code',
    'label_field' => 'semantic_id',
    'add' => '0.2',
  ],

  'getIndices' => fn() => [
    'UI_semantic_id' => ['fields' => ['semantic_id' => TRUE], 'unique' => TRUE, 'add' => '0.2'],
    'I_dfc_type' => ['fields' => ['dfc_type' => TRUE], 'add' => '0.2'],
    'I_container' => ['fields' => ['container' => TRUE], 'add' => '0.2'],
    'I_owner_id' => ['fields' => ['owner_id' => TRUE], 'add' => '0.2'],
  ],

  'getFields' => fn() => [
    'id' => [
      'title' => ts('DFC Resource ID', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
      'add' => '0.2',
    ],
    'semantic_id' => [
      'title' => ts('DFC @id', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'varchar(512)',
      'input_type' => 'Text',
      'required' => TRUE,
      'description' => ts('Absolute or document-relative JSON-LD @id; uniqueness required for references.', ['domain' => 'dfc_civicrm']),
      'add' => '0.2',
    ],
    'dfc_type' => [
      'title' => ts('DFC @type', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'varchar(128)',
      'input_type' => 'Text',
      'required' => TRUE,
      'description' => ts('Primary @type, e.g. dfc-b:PhysicalPlace, geojson:Feature, geojson:Polygon.', ['domain' => 'dfc_civicrm']),
      'add' => '0.2',
    ],
    'container' => [
      'title' => ts('Container', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'varchar(128)',
      'input_type' => 'Text',
      'required' => FALSE,
      'description' => ts('Optional LDP/container name for listing; explicit links remain in JSON-LD.', ['domain' => 'dfc_civicrm']),
      'add' => '0.2',
    ],
    'owner_id' => [
      'title' => ts('Owner resource id', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => FALSE,
      'description' => ts('Optional local owner relation; not a substitute for DFC @id references.', ['domain' => 'dfc_civicrm']),
      'entity_reference' => ['entity' => 'DfcResource', 'key' => 'id', 'on_delete' => 'SET NULL'],
      'add' => '0.2',
    ],
    'json_ld' => [
      'title' => ts('JSON-LD', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'longtext',
      'input_type' => 'TextArea',
      'required' => TRUE,
      'description' => ts('Canonical conforming JSON-LD node; @context may be added on output.', ['domain' => 'dfc_civicrm']),
      'add' => '0.2',
    ],
    'created_date' => [
      'title' => ts('Created', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'timestamp',
      'input_type' => 'Text',
      'required' => FALSE,
      'default' => 'CURRENT_TIMESTAMP',
      'add' => '0.2',
    ],
    'modified_date' => [
      'title' => ts('Modified', ['domain' => 'dfc_civicrm']),
      'sql_type' => 'timestamp',
      'input_type' => 'Text',
      'required' => FALSE,
      'default' => 'CURRENT_TIMESTAMP',
      'add' => '0.2',
    ],
  ],
];
