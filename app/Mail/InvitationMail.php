<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Users\InvitationLinkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invites someone to the workspace, with the link where they choose their
 * password.
 */
final class InvitationMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public User $user,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'You are invited to '.app(OrganizationSettingsService::class)->current()->name.' on DonorOS',
        );
    }

    public function content(): Content
    {
        $links = app(InvitationLinkService::class);

        return new Content(
            view: 'mail.invitation',
            text: 'mail.invitation-text',
            with: [
                'name' => $this->user->name,
                'organization' => app(OrganizationSettingsService::class)->current()->name,
                'role' => $this->user->role,
                'url' => $links->for($this->user),
                'expires' => $links->expiresAt($this->user),
            ],
        );
    }
}
