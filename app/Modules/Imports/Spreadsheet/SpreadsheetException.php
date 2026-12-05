<?php

declare(strict_types=1);

namespace App\Modules\Imports\Spreadsheet;

/** A file the owner uploaded cannot be read; the message is shown to them as-is. */
final class SpreadsheetException extends \RuntimeException {}
