<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What makes a row the same as another row of its run, kept while the run
 * is checked. Written by `ImportRowKeys` and by nothing else, and removed
 * when the check ends.
 *
 * @property int $id
 * @property int $import_run_id
 * @property string $key The SHA-256 of the key.
 * @property int $row_number The first row the key was seen on.
 * @property-read ImportRun $run
 */
#[Fillable(['import_run_id', 'key', 'row_number'])]
class ImportRunRowKey extends Model
{
    public $timestamps = false;

    /**
     * @return BelongsTo<ImportRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class, 'import_run_id');
    }
}
