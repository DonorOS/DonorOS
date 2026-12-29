<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Actions\Mcp\Data\DraftContactData;
use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Adds a constituent, or sets how one is reached, for an AI connection
 * (RFC 003, section 2). It writes through the actions the workspace uses,
 * and adds one rule of its own: an email address already on file belongs
 * to that constituent, so a connection never makes a second record for it.
 *
 * A refusal names a constituent by id only, because the audit log keeps
 * the words of a refusal.
 */
final class DraftDonorAction
{
    public function __construct(
        private readonly CreateConstituentAction $create,
        private readonly SyncPrimaryContactAction $contact,
        private readonly ManageAddressesAction $addresses,
        private readonly LogInteractionAction $notes,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function create(ConstituentData $data, DraftContactData $contact): Constituent
    {
        return DB::transaction(function () use ($data, $contact): Constituent {
            $this->refuseEmailOnFile($contact->email);

            return $this->applyContact($this->create->handle($data), $contact);
        });
    }

    /**
     * Make each value given the constituent's primary one. The email address
     * and phone number they had stay on file. A person's address is their
     * household's, so it changes for everyone who lives there.
     *
     * The change takes effect at once, unlike a batch a connection drafts,
     * so it leaves a note on the constituent's timeline that says which
     * details were set, for whom, and through which connection. The note
     * holds none of the details themselves.
     *
     * @throws InvariantViolationException
     */
    public function updateContact(Constituent $constituent, DraftContactData $contact, User $author, string $connection): Constituent
    {
        if ($contact->isEmpty()) {
            throw new InvariantViolationException('Give an email address, a phone number, or a mailing address to set.');
        }

        if ($constituent->archived_at !== null) {
            throw new InvariantViolationException("Constituent {$constituent->id} is archived. A person restores them in DonorOS before their details change.");
        }

        return DB::transaction(function () use ($constituent, $contact, $author, $connection): Constituent {
            $this->refuseEmailOnFile($contact->email, $constituent);

            $constituent = $this->applyContact($constituent, $contact);

            $this->notes->handle(new InteractionData(
                type: InteractionType::Note,
                constituent: $constituent,
                subject: 'Contact details changed through an AI connection',
                body: $this->whatChanged($contact),
                author: $author,
                createdVia: $connection,
            ));

            return $constituent;
        });
    }

    /**
     * Which details were set, in words, and never the details.
     */
    private function whatChanged(DraftContactData $contact): string
    {
        $set = array_keys(array_filter([
            'primary email address' => filled($contact->email),
            'primary phone number' => filled($contact->phone),
            'primary mailing address' => $contact->address !== null,
        ]));

        return sprintf(
            'A new %s %s set. What was on file before is kept, and is no longer primary.',
            Arr::join($set, ', ', ' and '),
            count($set) === 1 ? 'was' : 'were',
        );
    }

    /**
     * @throws InvariantViolationException
     */
    private function applyContact(Constituent $constituent, DraftContactData $contact): Constituent
    {
        $this->contact->handle($constituent, $contact->email, $contact->phone);

        if ($contact->address !== null) {
            $this->addresses->add($constituent->household ?? $constituent, $contact->address, makePrimary: true);
        }

        return $constituent->refresh();
    }

    /**
     * @throws InvariantViolationException
     */
    private function refuseEmailOnFile(?string $email, ?Constituent $except = null): void
    {
        if (blank($email)) {
            return;
        }

        $holder = Constituent::query()
            ->whereHas('emailAddresses', fn (Builder $query) => $query->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))]))
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->value('id');

        if ($holder !== null) {
            throw new InvariantViolationException("That email address is already on file for constituent {$holder}. Use that record, or ask a person to merge the two in DonorOS.");
        }
    }
}
