<?php

declare(strict_types=1);

namespace App\Controller;

use App\MessageGroups\MessageGroupActionRequester;
use App\Snapshot\ReplyAwaiter;
use App\Snapshot\ServiceScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 */
final class MessageGroupActionController extends AbstractController
{
    public function __construct(private readonly MessageGroupActionRequester $requester, private readonly ReplyAwaiter $awaiter)
    {
    }

    #[Route('/services/{service}/message-groups/{groupId}/release', name: 'service_message_groups_release', methods: ['POST'], requirements: ['service' => '[^/]+', 'groupId' => '[^/]+'])]
    public function release(string $service, string $groupId, Request $request): RedirectResponse
    {
        return $this->act(action: 'release', service: $service, groupId: $groupId, releaseRequested: $this->releaseRequestedOf($request));
    }

    #[Route('/services/{service}/message-groups/{groupId}/discard', name: 'service_message_groups_confirm_discard', methods: ['GET'], requirements: ['service' => '[^/]+', 'groupId' => '[^/]+'])]
    public function confirmDiscard(string $service, string $groupId, Request $request): Response
    {
        $scope = ServiceScope::fromKey($service);

        return $this->render('services/confirm_discard.html.twig', ['service' => $scope->service, 'tenant' => $scope->tenant, 'scopeKey' => $scope->key(), 'groupId' => $groupId, 'releaseRequested' => $this->releaseRequestedOf($request)]);
    }

    #[Route('/services/{service}/message-groups/{groupId}/discard', name: 'service_message_groups_discard', methods: ['POST'], requirements: ['service' => '[^/]+', 'groupId' => '[^/]+'])]
    public function discard(string $service, string $groupId, Request $request): RedirectResponse
    {
        return $this->act(action: 'discard', service: $service, groupId: $groupId, releaseRequested: $this->releaseRequestedOf($request));
    }

    /**
     * @return list<string>
     */
    private function releaseRequestedOf(Request $request): array
    {
        $releaseRequested = $request->isMethod('POST') ? $request->request->all()['releaseRequested'] ?? [] : $request->query->all()['releaseRequested'] ?? [];

        return array_values(array_filter(array_map('strval', (array) $releaseRequested), static fn (string $groupId): bool => $groupId !== ''));
    }

    /**
     * @param list<string> $releaseRequested
     */
    private function act(string $action, string $service, string $groupId, array $releaseRequested): RedirectResponse
    {
        $scope = ServiceScope::fromKey($service);
        $result = $this->requester->send(scope: $scope, action: $action, groupId: $groupId);
        $this->awaiter->await([$result]);

        return $this->redirectToRoute('service_message_groups', ['service' => $scope->key(), 'action' => $action, 'status' => $result->failed ? 'send_failed' : 'requested', 'groupId' => $groupId, 'releaseRequested' => array_values(array_diff($releaseRequested, [$groupId]))]);
    }
}
