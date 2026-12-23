<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use RuntimeException;

/**
 * The cache let go of part of the soft credits a run was using. The source
 * reads them again and carries on.
 */
final class DirectoryLost extends RuntimeException {}
