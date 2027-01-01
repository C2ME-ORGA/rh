<?php

namespace App\Shared\Storage\Exceptions;

use RuntimeException;

/**
 * Échec technique d'une opération de stockage.
 *
 * Les implémentations doivent lever cette exception lorsque le filesystem
 * retourne `false` ou échoue, sans exposer de chemin physique interne.
 */
final class StorageOperationException extends RuntimeException {}
