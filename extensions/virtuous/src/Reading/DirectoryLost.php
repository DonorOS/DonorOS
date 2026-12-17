<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Reading;

use RuntimeException;

/**
 * The cache let go of part of the contact directory. Whom a contact's
 * records go to can no longer be told, so the directory is read again
 * before another gift or note is handed over.
 */
final class DirectoryLost extends RuntimeException {}
