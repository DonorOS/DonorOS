<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Reading;

use RuntimeException;

/**
 * The cache let go of the household directory, or of part of it. Which
 * household a contact is in can no longer be told, so the households are
 * read again before another contact is handed over.
 */
final class DirectoryLost extends RuntimeException {}
