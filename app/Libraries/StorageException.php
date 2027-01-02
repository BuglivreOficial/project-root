<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/** O armazenamento falhou (o arquivo enviado pode estar correto). */
final class StorageException extends RuntimeException
{
}
