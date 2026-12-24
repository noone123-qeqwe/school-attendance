<?php

namespace App\Exceptions;

use RuntimeException;

/** A file that cannot be imported. The message is shown to the administrator, so keep file contents out of it. */
class MisFileRejected extends RuntimeException
{
}
