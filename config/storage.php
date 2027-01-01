<?php

return [

    'documents' => [
        /*
        |--------------------------------------------------------------------------
        | Limite de taille d'un document
        |--------------------------------------------------------------------------
        |
        | Le contenu binaire est actuellement transporté sous forme de chaîne PHP
        | en mémoire. Cette limite évite qu'un document trop volumineux épuise la
        | mémoire du processus ou soit écrit sur le disque privé.
        |
        */
        'max_file_size_bytes' => (int) env('STORAGE_DOCUMENT_MAX_FILE_SIZE_BYTES', 10 * 1024 * 1024),
    ],

];
