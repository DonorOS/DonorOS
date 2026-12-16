<?php

declare(strict_types=1);

namespace App\Actions\Funds;

use App\Actions\Funds\Data\FundData;
use App\Exceptions\InvariantViolationException;
use App\Models\Fund;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates and changes funds, for the workspace, for setup, and for an
 * import alike.
 *
 * No two funds share a name or a code, whatever the case of their letters.
 * A fund is never deleted: `ArchiveRecordAction` takes it out of use.
 */
final class ManageFundsAction
{
    public const int NAME_LIMIT = 255;

    public const int CODE_LIMIT = 32;

    public const int GL_CODE_LIMIT = 64;

    /**
     * @throws InvariantViolationException
     */
    public function create(FundData $data): Fund
    {
        return $this->saving(fn (): Fund => $this->save(new Fund, $data));
    }

    /**
     * @throws InvariantViolationException
     */
    public function update(Fund $fund, FundData $data): Fund
    {
        return $this->saving(fn (): Fund => $this->save(
            Fund::query()->whereKey($fund->getKey())->lockForUpdate()->firstOrFail(),
            $data,
        ));
    }

    /**
     * @throws InvariantViolationException
     */
    private function save(Fund $fund, FundData $data): Fund
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $data->name));
        $code = $this->optional($data->code);
        $glCode = $this->optional($data->glCode);
        $description = $this->optional($data->description);

        if ($name === '') {
            throw new InvariantViolationException('Give the fund a name.');
        }

        if (mb_strlen($name) > self::NAME_LIMIT) {
            throw new InvariantViolationException('A fund\'s name can be at most '.self::NAME_LIMIT.' characters.');
        }

        if ($code !== null && mb_strlen($code) > self::CODE_LIMIT) {
            throw new InvariantViolationException('A fund\'s code can be at most '.self::CODE_LIMIT.' characters.');
        }

        if ($glCode !== null && mb_strlen($glCode) > self::GL_CODE_LIMIT) {
            throw new InvariantViolationException('A GL code can be at most '.self::GL_CODE_LIMIT.' characters.');
        }

        if ($this->others($fund)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new InvariantViolationException("Another fund is already named {$name}.");
        }

        if ($code !== null && $this->others($fund)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->exists()) {
            throw new InvariantViolationException("Another fund already has the code {$code}.");
        }

        $fund->fill([
            'name' => $name,
            'code' => $code,
            'gl_code' => $glCode,
            'restriction' => $data->restriction,
            'description' => $description,
            'is_public' => $data->isPublic,
        ])->save();

        return $fund;
    }

    /**
     * @return Builder<Fund>
     */
    private function others(Fund $fund): Builder
    {
        return Fund::query()->when($fund->exists, fn (Builder $query) => $query->whereKeyNot($fund->getKey()));
    }

    private function optional(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Two people who save the same name at the same moment are told what
     * one of them would have been told a moment later.
     *
     * @param  Closure(): Fund  $work
     *
     * @throws InvariantViolationException
     */
    private function saving(Closure $work): Fund
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw new InvariantViolationException('Another fund already has that name or code.');
        }
    }
}
