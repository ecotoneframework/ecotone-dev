<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeadLetter\DeadLetterAction;
use App\DeadLetter\DeadLetterActionRequester;
use App\DeadLetter\DeadLetterFilter;
use App\DeadLetter\DeadLetterNotice;
use App\DeadLetter\DeadLetterOverview;
use App\Snapshot\ReplyAwaiter;
use App\Snapshot\ServiceScope;
use App\Snapshot\ServiceSnapshot;
use App\Snapshot\ServiceStatus;
use App\Snapshot\Snapshots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DeadLetterActionController extends AbstractController
{
    public function __construct(
        private readonly Snapshots $snapshots,
        private readonly DeadLetterActionRequester $requester,
        private readonly ReplyAwaiter $awaiter,
    ) {
    }

    #[Route('/dead-letters/actions', name: 'dead_letter_actions', methods: ['POST'])]
    public function act(Request $request): Response
    {
        $failure = (string) $request->request->get('failure', '');
        $deleteFailure = (string) $request->request->get('deleteFailure', '');
        $byFailure = $failure !== '' || $deleteFailure !== '';
        $replayPartition = (string) $request->request->get('replayPartition', '');
        $deletePartition = (string) $request->request->get('deletePartition', '');
        $byPartition = $replayPartition !== '' || $deletePartition !== '';
        $selected = $byPartition
            ? $this->selectionOfPartition($replayPartition !== '' ? $replayPartition : $deletePartition, onlyTheOldest: $replayPartition !== '')
            : $request->request->all('selected');
        $replay = $byFailure ? $failure !== '' : ($byPartition ? $replayPartition !== '' : $request->request->get('action') === 'replay');
        $filter = DeadLetterFilter::fromInput($request->request);
        $byFilter = $request->request->get('scope') === 'filter';
        if (($invalidDate = $filter->invalidDateField()) !== null) {
            return $this->back($filter, DeadLetterNotice::invalidDate($invalidDate));
        }

        $actions = $byFailure
            ? $this->actionsForFailure($replay ? $failure : $deleteFailure, $replay, $request->request->all()['targetChannel'] ?? [])
            : ($byFilter
            ? $this->actionsForFilter($filter, $replay, $replay ? trim((string) $request->request->get('targetChannel', '')) : '')
            : $this->actionsForSelection($selected, $replay, $replay ? $request->request->all()['targetChannel'] ?? [] : []));
        if ($actions instanceof DeadLetterNotice) {
            return $this->back($filter, $actions);
        }
        if (! $replay && $request->request->get('confirm') !== '1') {
            return $this->render('dead_letters/confirm_delete.html.twig', [
                'filter' => $filter,
                'services' => array_keys($actions),
                'selection' => $byFilter || $byFailure ? [] : $this->selectedIds($selected),
                'deleteFailure' => $byFailure ? $deleteFailure : '',
                'failure' => $byFailure ? $this->failureOf($deleteFailure) : null,
                'matchingCount' => $byFilter ? DeadLetterOverview::matchingCount($this->snapshots->scopes(), $filter) : null,
                'scopeService' => $this->scopeServiceOf($filter, $byFailure ? $deleteFailure : ''),
            ]);
        }

        $failureLabel = $byFailure ? DeadLetterOverview::failureLabel($this->failureOf($failure !== '' ? $failure : $deleteFailure)) : '';
        $replayTrace = '';
        $replayNotTracedBy = '';
        $failed = [];
        $results = [];
        foreach ($actions as $service => $action) {
            $result = $this->requester->send(ServiceScope::fromKey($service), $action);
            $results[] = $result;
            if ($replayPartition !== '' && $result->tracingId !== null) {
                $replayTrace = $this->storesTraces($service) ? $result->tracingId : '';
                $replayNotTracedBy = $replayTrace === '' ? $service : '';
            }
            if ($result->failed) {
                $failed[] = $service;
            }
        }
        $this->awaiter->await($results);

        return $this->back(self::filterAfterAction($filter, filterWasActedOn: $byFilter && $failed === []), $failed === []
            ? DeadLetterNotice::actionSent(
                action: $replay ? 'replay' : 'delete',
                services: array_keys($actions),
                affected: $this->affectedBy(array_keys($actions)),
                failure: $failureLabel,
                targetChannel: $replay ? self::targetChannelOf($request->request->all()['targetChannel'] ?? '') : '',
                replayedMessageIds: $replay && ! $byFilter && ! $byFailure ? $this->replayedIdsShownIn($selected) : [],
                replayTrace: $replayTrace,
                replayNotTracedBy: $replayNotTracedBy,
            )
            : DeadLetterNotice::sendFailed($failed));
    }

    private static function filterAfterAction(DeadLetterFilter $filter, bool $filterWasActedOn): DeadLetterFilter
    {
        return $filterWasActedOn ? DeadLetterFilter::fromInput(new InputBag(['service' => $filter->service])) : $filter;
    }

    /**
     * @param array<mixed> $selected
     * @return list<string>
     */
    private function replayedIdsShownIn(array $selected): array
    {
        return array_slice(array_merge(...array_values($this->selectedIds($selected))), 0, DeadLetterNotice::REPLAYED_IDS_SHOWN);
    }

    private function storesTraces(string $service): bool
    {
        foreach ($this->snapshots->scopes() as $snapshot) {
            if ($snapshot->scope() === $service) {
                return is_array($snapshot->snapshot['tracing'] ?? null);
            }
        }

        return false;
    }

    /**
     * @return array<string, list<string>>
     */
    private function selectionOfPartition(string $partition, bool $onlyTheOldest): array
    {
        $decoded = json_decode($partition, true);
        if (! is_array($decoded) || count($decoded) !== 3 || ! array_is_list($decoded) || array_filter($decoded, is_string(...)) !== $decoded) {
            return [];
        }
        [$service, $trackingName, $partitionKey] = $decoded;
        $heldPartition = DeadLetterOverview::heldPartition($this->snapshots->scopes(), $service, $trackingName, $partitionKey);
        if ($heldPartition === null) {
            return [];
        }

        return [$service => $onlyTheOldest ? [$heldPartition['oldestMessageId']] : $heldPartition['messageIds']];
    }

    /**
     * @return array<string, DeadLetterAction>|DeadLetterNotice
     */
    private function actionsForFailure(string $failure, bool $replay, mixed $targetChannels): array|DeadLetterNotice
    {
        $decoded = json_decode($failure, true);
        if (! is_array($decoded) || count($decoded) !== 2 || ! array_is_list($decoded) || array_filter($decoded, is_string(...)) !== $decoded || preg_match('/^[0-9a-f]{12}$/', $decoded[1]) !== 1) {
            return DeadLetterNotice::nothingSelected();
        }
        [$service, $failureId] = $decoded;
        $configured = $this->servicesWithDeadLetters($service);
        if ($configured instanceof DeadLetterNotice) {
            return $configured;
        }
        $targetChannel = $replay && is_array($targetChannels) && is_string($targetChannels[$service] ?? null) ? trim($targetChannels[$service]) : '';
        if ($targetChannel !== '' && ! $this->registersChannel($service, $targetChannel)) {
            return DeadLetterNotice::unknownChannel($service, $targetChannel);
        }

        return [$service => $replay ? DeadLetterAction::replayMatching(['failureId' => $failureId], $targetChannel) : DeadLetterAction::deleteMatching(['failureId' => $failureId])];
    }

    private function scopeServiceOf(DeadLetterFilter $filter, string $failure): ?string
    {
        $decoded = json_decode($failure, true);
        $service = is_array($decoded) && is_string($decoded[0] ?? null) ? $decoded[0] : $filter->service;

        return $service === '' ? null : $service;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function failureOf(string $failure): ?array
    {
        $decoded = json_decode($failure, true);

        return is_array($decoded) && count($decoded) === 2 && is_string($decoded[0] ?? null) && is_string($decoded[1] ?? null) ? DeadLetterOverview::failure($this->snapshots->scopes(), $decoded[0], $decoded[1]) : null;
    }

    /**
     * @param list<string> $services
     */
    private function affectedBy(array $services): ?int
    {
        $affected = 0;
        foreach ($this->snapshots->scopes() as $snapshot) {
            if (! in_array($snapshot->scope(), $services, true)) {
                continue;
            }
            if ($snapshot->status !== ServiceStatus::Connected || ! is_int($snapshot->snapshot['deadLetterAction']['affected'] ?? null)) {
                return null;
            }
            $affected += $snapshot->snapshot['deadLetterAction']['affected'];
        }

        return $affected;
    }

    /**
     * @return array<string, DeadLetterAction>|DeadLetterNotice
     */
    private function actionsForFilter(DeadLetterFilter $filter, bool $replay, string $targetChannel): array|DeadLetterNotice
    {
        if ($filter->hasSearch()) {
            return DeadLetterNotice::searchNotStored();
        }
        if (! $filter->hasStoredConditions()) {
            return DeadLetterNotice::noFilterCondition();
        }

        $services = $this->servicesWithDeadLetters($filter->service);
        if ($services instanceof DeadLetterNotice) {
            return $services;
        }
        if ($targetChannel !== '') {
            if ($filter->service === '') {
                return DeadLetterNotice::targetNeedsService();
            }
            if (! $this->registersChannel($filter->service, $targetChannel)) {
                return DeadLetterNotice::unknownChannel($filter->service, $targetChannel);
            }
        }
        $services = DeadLetterOverview::withoutServicesSharingAnEarlierStore($this->snapshots->scopes(), $services);
        $conditions = $filter->storedConditions();
        $action = $replay ? DeadLetterAction::replayMatching($conditions, $targetChannel) : DeadLetterAction::deleteMatching($conditions);

        return array_fill_keys($services, $action);
    }

    /**
     * @param array<mixed> $selected
     * @return array<string, DeadLetterAction>|DeadLetterNotice
     */
    private function actionsForSelection(array $selected, bool $replay, mixed $targetChannels): array|DeadLetterNotice
    {
        if (! is_array($targetChannels)) {
            return DeadLetterNotice::targetPerService();
        }

        $idsByService = $this->selectedIds($selected);
        if ($idsByService === []) {
            return DeadLetterNotice::nothingSelected();
        }

        $configured = $this->servicesWithDeadLetters(null);
        $actions = [];
        foreach ($idsByService as $service => $messageIds) {
            if (! is_array($configured) || ! in_array($service, $configured, true)) {
                return DeadLetterNotice::notConfigured($service);
            }
            $targetChannel = is_string($targetChannels[$service] ?? null) ? trim($targetChannels[$service]) : '';
            if ($targetChannel !== '' && ! $this->registersChannel($service, $targetChannel)) {
                return DeadLetterNotice::unknownChannel($service, $targetChannel);
            }
            $actions[$service] = $replay ? DeadLetterAction::replayIds($messageIds, $targetChannel) : DeadLetterAction::deleteIds($messageIds);
        }

        return $actions;
    }

    /**
     * @param array<mixed> $selected
     * @return array<string, list<string>>
     */
    private function selectedIds(array $selected): array
    {
        $idsByService = [];
        foreach ($selected as $service => $messageIds) {
            $messageIds = array_values(array_filter(is_array($messageIds) ? $messageIds : [], static fn (mixed $messageId) => is_string($messageId) && $messageId !== ''));
            if ($messageIds !== []) {
                $idsByService[(string) $service] = $messageIds;
            }
        }

        return $idsByService;
    }

    /**
     * @return list<string>|DeadLetterNotice
     */
    private function servicesWithDeadLetters(?string $onlyService): array|DeadLetterNotice
    {
        $snapshots = $this->snapshots->scopes();
        if ($onlyService !== null && $onlyService !== '' && ! in_array($onlyService, array_map(static fn (ServiceSnapshot $snapshot) => $snapshot->scope(), $snapshots), true)) {
            return DeadLetterNotice::unknownService();
        }

        $services = [];
        foreach ($snapshots as $snapshot) {
            if (($onlyService === null || $onlyService === '' || $onlyService === $snapshot->scope() || $onlyService === $snapshot->service) && is_array($snapshot->snapshot['deadLetters'] ?? null)) {
                $services[] = $snapshot->scope();
            }
        }
        if ($services === []) {
            return $onlyService !== null && $onlyService !== '' ? DeadLetterNotice::notConfigured($onlyService) : DeadLetterNotice::noDeadLettersAnywhere();
        }

        return $services;
    }

    private function registersChannel(string $service, string $channel): bool
    {
        return in_array($channel, DeadLetterOverview::channelsByService($this->snapshots->scopes())[$service] ?? [], true);
    }

    private function back(DeadLetterFilter $filter, DeadLetterNotice $notice): RedirectResponse
    {
        return new RedirectResponse($this->generateUrl('dead_letters', $notice->toQuery() + $filter->toQuery()));
    }

    private static function targetChannelOf(mixed $targetChannel): string
    {
        if (is_array($targetChannel)) {
            $targetChannel = implode(', ', array_unique(array_filter(array_map(static fn (mixed $channel): string => is_string($channel) ? trim($channel) : '', $targetChannel))));
        }

        return is_string($targetChannel) ? trim($targetChannel) : '';
    }
}
