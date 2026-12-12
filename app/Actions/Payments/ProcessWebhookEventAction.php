<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Payments\Data\WebhookOutcome;
use App\Actions\Payments\Data\WebhookResult;
use App\Contracts\Payments\Data\InstallmentFailed;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\SubscriptionChanged;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\WebhookEventStatus;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\PaymentWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Works one gateway event against the ledger, once.
 *
 * The event's row is locked for as long as it is worked, so two deliveries
 * of the same event cannot both be applied, and one that is already dealt
 * with is left alone. What the event changes is written in a transaction
 * of its own inside that lock: it is kept whole or not at all, and either
 * way the row records what happened.
 *
 * A rule that refuses the event is a matter for a person, and the gateway
 * is not asked to send it again. Anything else may pass on another
 * delivery, so the gateway is asked to retry. That includes two events
 * about one payment applied at the same moment: the unique indexes let one
 * through, and the other finds the payment recorded when it comes again.
 */
final class ProcessWebhookEventAction
{
    public function __construct(
        private readonly RecordGatewayGiftAction $recordGift,
        private readonly RecordInstallmentAction $recordInstallment,
        private readonly UpdateRecurringPlanAction $updatePlan,
        private readonly ReverseGatewayGiftAction $reverse,
    ) {}

    public function handle(PaymentGateway $gateway, PaymentWebhookEvent $record, WebhookEvent $event): WebhookResult
    {
        return DB::transaction(function () use ($gateway, $record, $event): WebhookResult {
            $record = PaymentWebhookEvent::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($record->status->isSettled()) {
                return new WebhookResult($record, wasDuplicate: true);
            }

            $record->forceFill(['attempts' => $record->attempts + 1]);
            $shouldRetry = false;

            try {
                $outcome = DB::transaction(fn (): WebhookOutcome => $this->apply($gateway, $event));

                $record->forceFill([
                    'status' => $outcome->status,
                    'summary' => Str::limit($outcome->summary, 250),
                    'error' => null,
                    'processed_at' => now(),
                ]);
            } catch (InvariantViolationException $exception) {
                $record->forceFill(['status' => WebhookEventStatus::Failed, 'error' => $exception->getMessage()]);
            } catch (GatewayUnavailableException $exception) {
                $shouldRetry = true;
                $record->forceFill(['status' => WebhookEventStatus::Failed, 'error' => $exception->getMessage()]);
            } catch (UniqueConstraintViolationException) {
                // Two events about one payment were applied at the same
                // moment, and the database let one of them through.
                $shouldRetry = true;
                $record->forceFill([
                    'status' => WebhookEventStatus::Failed,
                    'error' => 'Another event was recording the same payment at the same moment. This one will be delivered again.',
                ]);
            } catch (Throwable $exception) {
                report($exception);

                $shouldRetry = true;
                $record->forceFill([
                    'status' => WebhookEventStatus::Failed,
                    'error' => 'The event could not be processed because of an unexpected error. It is in the application log.',
                ]);
            }

            $record->save();

            return new WebhookResult($record, shouldRetry: $shouldRetry);
        });
    }

    /**
     * @throws InvariantViolationException
     * @throws GatewayUnavailableException
     */
    private function apply(PaymentGateway $gateway, WebhookEvent $event): WebhookOutcome
    {
        $notification = $gateway->interpret($event);
        $provider = $gateway->provider();

        return match (true) {
            $notification instanceof PaymentSucceeded => $this->recordGift->handle($provider, $notification),
            $notification instanceof InstallmentPaid => $this->recordInstallment->handle($provider, $notification),
            $notification instanceof InstallmentFailed => $this->updatePlan->flagFailure($provider, $notification),
            $notification instanceof SubscriptionChanged => $this->updatePlan->sync($provider, $notification),
            $notification instanceof PaymentReturned => $this->reverse->handle($provider, $notification),
            $notification instanceof NothingToRecord => WebhookOutcome::skipped($notification->reason),
            default => WebhookOutcome::skipped('DonorOS does not act on this event.'),
        };
    }
}
