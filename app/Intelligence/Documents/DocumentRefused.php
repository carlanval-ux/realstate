<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use RuntimeException;

/** A document that cannot be generated or shared; the message, in the user's language, can be shown as it is. */
final class DocumentRefused extends RuntimeException {}
