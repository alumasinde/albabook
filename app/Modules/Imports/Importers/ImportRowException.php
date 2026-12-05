<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

/** A row that passed the preview but cannot be saved now (e.g. the slot was taken meanwhile). */
final class ImportRowException extends \RuntimeException {}
