<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Search Engine
    |--------------------------------------------------------------------------
    |
    | This option controls the default search connection that gets used while
    | using Laravel Scout. This connection is used when syncing all models
    | to the search service. You should adjust this based on your needs.
    |
    | Supported: "algolia", "meilisearch", "typesense",
    |            "database", "collection", "null"
    |
    */

    'driver' => env('SCOUT_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Index Prefix
    |--------------------------------------------------------------------------
    |
    | Here you may specify a prefix that will be applied to all search index
    | names used by Scout. This prefix may be useful if you have multiple
    | "tenants" or applications sharing the same search infrastructure.
    |
    | The default is empty, which keeps the index names the installation has
    | always used. A derived prefix renames every index, so an existing
    | Meilisearch instance would answer "index not found" until the data was
    | imported again under the new names. Set SCOUT_PREFIX only when the
    | installation actually shares a Meilisearch instance, and import the
    | searchable models afterwards so both index sets exist.
    |
    */

    'prefix' => (string) env('SCOUT_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue Data Syncing
    |--------------------------------------------------------------------------
    |
    | This option allows you to control if the operations that sync your data
    | with your search engines are queued. When this is set to "true" then
    | all automatic data syncing will get queued for better performance.
    |
    | Indexing is queued by default because a synchronous index is a blocking
    | HTTP call to the search engine inside the request that saved the model.
    | On a bulk import that call dominates the response time. The jobs are
    | pushed to a dedicated "scout" queue so a slow search engine cannot
    | starve the queues that serve the application.
    |
    | Set SCOUT_QUEUE=false to index synchronously again. The queue needs a
    | worker: Horizon serves it from the "supervisor-1" supervisor, and the
    | local and container stacks listen for it explicitly.
    |
    */

    'queue' => filter_var(env('SCOUT_QUEUE', true), FILTER_VALIDATE_BOOLEAN)
        ? [
            'connection' => env('SCOUT_QUEUE_CONNECTION'),
            'queue' => env('SCOUT_QUEUE_NAME', 'scout'),
        ]
        : false,

    /*
    |--------------------------------------------------------------------------
    | Database Transactions
    |--------------------------------------------------------------------------
    |
    | This configuration option determines if your data will only be synced
    | with your search indexes after every open database transaction has
    | been committed, thus preventing any discarded data from syncing.
    |
    | Note that Scout itself does not read this flag; it is honoured through
    | the queue connection, which is configured with "after_commit" so the
    | indexing job is only pushed once the transaction that produced the
    | model has been committed.
    |
    */

    'after_commit' => true,

    /*
    |--------------------------------------------------------------------------
    | Chunk Sizes
    |--------------------------------------------------------------------------
    |
    | These options allow you to control the maximum chunk size when you are
    | mass importing data into the search engine. This allows you to fine
    | tune each of these chunk sizes based on the power of the servers.
    |
    */

    'chunk' => [
        'searchable' => 500,
        'unsearchable' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Soft Deletes
    |--------------------------------------------------------------------------
    |
    | This option allows to control whether to keep soft deleted records in
    | the search indexes. Maintaining soft deleted records can be useful
    | if your application still needs to search for the records later.
    |
    */

    'soft_delete' => true,

    /*
    |--------------------------------------------------------------------------
    | Identify User
    |--------------------------------------------------------------------------
    |
    | This option allows you to control whether to notify the search engine
    | of the user performing the search. This is sometimes useful if the
    | engine supports any analytics based on this application's users.
    |
    | Supported engines: "algolia"
    |
    */

    'identify' => env('SCOUT_IDENTIFY', true),

    /*
    |--------------------------------------------------------------------------
    | Algolia Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Algolia settings. Algolia is a cloud hosted
    | search engine which works great with Scout out of the box. Just plug
    | in your application ID and admin API key to get started searching.
    |
    */

    'algolia' => [
        'id' => env('ALGOLIA_APP_ID', ''),
        'secret' => env('ALGOLIA_SECRET', ''),
        'index-settings' => [
            // 'users' => [
            //     'searchableAttributes' => ['id', 'name', 'email'],
            //     'attributesForFaceting'=> ['filterOnly(email)'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Meilisearch Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Meilisearch settings. Meilisearch is an open
    | source search engine with minimal configuration. Below, you can state
    | the host and key information for your own Meilisearch installation.
    |
    | See: https://www.meilisearch.com/docs/learn/configuration/instance_options#all-instance-options
    |
    */

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
        'key' => env('MEILISEARCH_KEY'),
        'index-settings' => [
            App\Models\User::class => [
                'filterableAttributes' => ['id', 'school_id', 'name', 'email', '__soft_deleted'],
            ],
            App\Models\Student::class => [
                'filterableAttributes' => ['school_id', '__soft_deleted'],
                'searchableAttributes' => ['id', 'student_id', 'full_name', 'first_name', 'last_name', 'middle_name', 'email', 'lrn', 'course_code', 'course_title'],
            ],
            App\Models\Faculty::class => [
                'filterableAttributes' => ['school_id', '__soft_deleted'],
                'searchableAttributes' => ['id', 'first_name', 'last_name', 'middle_name', 'email', 'department'],
            ],
            App\Models\Classes::class => [
                'filterableAttributes' => ['school_id', 'school_year', 'semester', '__soft_deleted'],
                'searchableAttributes' => ['id', 'record_title', 'subject_code', 'subject_title', 'section', 'school_year', 'faculty'],
            ],
            App\Models\ClassEnrollment::class => [
                'filterableAttributes' => ['__soft_deleted'],
            ],
            App\Models\StudentEnrollment::class => [
                'filterableAttributes' => ['school_id', 'school_year', 'semester', 'status', '__soft_deleted'],
                'searchableAttributes' => ['id', 'student_id', 'student_number', 'student_name', 'course_code', 'school_year', 'status'],
            ],
            App\Models\Course::class => [
                'filterableAttributes' => ['school_id', '__soft_deleted'],
                'searchableAttributes' => ['id', 'code', 'title'],
            ],
            App\Models\Subject::class => [
                'filterableAttributes' => ['__soft_deleted'],
                'searchableAttributes' => ['id', 'code', 'title'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Typesense Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Typesense settings. Typesense is an open
    | source search engine using minimal configuration. Below, you will
    | state the host, key, and schema configuration for the instance.
    |
    */

    'typesense' => [
        'client-settings' => [
            'api_key' => env('TYPESENSE_API_KEY', 'xyz'),
            'nodes' => [
                [
                    'host' => env('TYPESENSE_HOST', 'localhost'),
                    'port' => env('TYPESENSE_PORT', '8108'),
                    'path' => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
                ],
            ],
            'nearest_node' => [
                'host' => env('TYPESENSE_HOST', 'localhost'),
                'port' => env('TYPESENSE_PORT', '8108'),
                'path' => env('TYPESENSE_PATH', ''),
                'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
            ],
            'connection_timeout_seconds' => env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS', 2),
            'healthcheck_interval_seconds' => env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS', 30),
            'num_retries' => env('TYPESENSE_NUM_RETRIES', 3),
            'retry_interval_seconds' => env('TYPESENSE_RETRY_INTERVAL_SECONDS', 1),
        ],
        // 'max_total_results' => env('TYPESENSE_MAX_TOTAL_RESULTS', 1000),
        'model-settings' => [
            // User::class => [
            //     'collection-schema' => [
            //         'fields' => [
            //             [
            //                 'name' => 'id',
            //                 'type' => 'string',
            //             ],
            //             [
            //                 'name' => 'name',
            //                 'type' => 'string',
            //             ],
            //             [
            //                 'name' => 'created_at',
            //                 'type' => 'int64',
            //             ],
            //         ],
            //         'default_sorting_field' => 'created_at',
            //     ],
            //     'search-parameters' => [
            //         'query_by' => 'name'
            //     ],
            // ],
        ],
        'import_action' => env('TYPESENSE_IMPORT_ACTION', 'upsert'),
    ],

];
