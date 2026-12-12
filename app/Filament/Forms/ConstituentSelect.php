<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Enums\ConstituentType;
use App\Models\Constituent;
use Filament\Forms\Components\Select;

/**
 * A search-as-you-type picker of constituents in use, by name or email.
 */
final class ConstituentSelect extends Select
{
    private ?ConstituentType $only = null;

    /** @var list<int> */
    private array $excluded = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->searchable()
            ->searchPrompt('Search by name or email')
            ->getSearchResultsUsing(fn (string $search): array => Constituent::query()
                ->active()
                ->search($search)
                ->when($this->only, fn ($query, ConstituentType $type) => $query->where('type', $type))
                ->whereKeyNot($this->excluded)
                ->orderBy('sort_name')
                ->limit(25)
                ->pluck('display_name', 'id')
                ->all())
            ->getOptionLabelUsing(fn (mixed $value): ?string => Constituent::query()
                ->whereKey($value)
                ->when($this->only, fn ($query, ConstituentType $type) => $query->where('type', $type))
                ->whereKeyNot($this->excluded)
                ->value('display_name'));
    }

    /**
     * Offer only individuals, or only organizations.
     */
    public function only(ConstituentType $type): static
    {
        $this->only = $type;

        return $this;
    }

    /**
     * Leave these constituents out of the results.
     */
    public function excluding(int ...$constituentIds): static
    {
        $this->excluded = array_values($constituentIds);

        return $this;
    }
}
