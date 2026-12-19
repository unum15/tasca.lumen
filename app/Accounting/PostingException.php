<?php

namespace App\Accounting;

use RuntimeException;

/** A document can't be posted (or unposted) as asked; nothing was changed. */
class PostingException extends RuntimeException
{
}
