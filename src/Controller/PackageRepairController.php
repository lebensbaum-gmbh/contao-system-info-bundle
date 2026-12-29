<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Controller;

use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceConflictException;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobLauncher;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Security\ActionRequestAuthenticator;
use Lebensbaum\ContaoSystemInfoBundle\Security\CredentialStore;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageRepair;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Throwable;

#[AsController]
final class PackageRepairController
{
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly ActionRequestAuthenticator $auth,
        private readonly MaintenanceJobStore $jobs,
        private readonly MaintenanceJobLauncher $launcher,
        private readonly PackageRepair $repair,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $credentials = $this->credentials->getCredentials();
        } catch (Throwable) {
            return $this->reply(['error' => 'service_not_configured'], 503);
        }
        if (!$this->auth->isAuthorized($request, $credentials['secret'])) {
            return $this->reply(['error' => 'unauthorized'], 401);
        }
        $body = json_decode($request->getContent(), true);
        $id = $body['request_id'] ?? null;
        $mode = $body['mode'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
            || !in_array($mode, ['audit', 'inspect', 'plugins-check', 'apply', 'status', 'agent-plan', 'agent-apply', ...PackageRepair::CORRECTIONS], true)) {
            return $this->reply(['error' => 'invalid_request'], 400);
        }
        $system = $credentials['system_id'];
        $base = ['system_id' => $system, 'api_version' => 1, 'request_id' => $id];
        try {
            if ('status' === $mode) {
                return $this->reply($base + ['progress' => $this->jobs->publicStatus($id, $system, 'repair')]);
            }
            if ('plugins-check' === $mode) {
                return $this->reply($base + ['plugins' => $this->jobs->runWhenIdle(fn () => $this->repair->checkPlugins())]);
            }
            if ('audit' === $mode) {
                return $this->reply($base + ['audit' => $this->jobs->runWhenIdle(fn () => $this->repair->audit())]);
            }
            if ('agent-plan' === $mode) {
                return $this->reply($base + ['agent' => $this->jobs->runWhenIdle(fn () => $this->repair->agent())]);
            }
            $agent = 'agent-apply' === $mode;
            $plan = $this->jobs->runWhenIdle(fn () => $this->repair->inspect());
            if ('inspect' === $mode) {
                return $this->reply($base + ['plan' => $plan, 'agent_update' => true, 'can_audit' => true]);
            }
            $hash = $body['hash'] ?? null;
            $backup = $body['backup_id'] ?? null;
            if (!is_string($backup) || !preg_match('/^[a-f0-9]{32}$/D', $backup)) {
                return $this->reply(['error' => 'invalid_request'], 400);
            }
            $correction = in_array($mode, PackageRepair::CORRECTIONS, true);
            $validPlan = $agent ? !$plan['differences'] : ($correction
                ? $mode === ($plan['correction']['mode'] ?? '') && ($plan['correction']['hash'] ?? '') === $hash
                : 'ok' === $plan['plugins']['state'] && $plan['hash'] === $hash && (bool) $plan['differences']);
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                || !$validPlan || '' !== $plan['maintenance']) {
                return $this->reply(['error' => 'repair_plan_changed'], 409);
            }
            $this->jobs->createFromRequest($id, $system, 'repair', ['hash' => $hash, 'backup_id' => $backup, 'agent' => $agent, 'mode' => $mode]);
            try {
                $this->launcher->launch($id);
            } catch (Throwable $e) {
                $this->jobs->progress($id, 'error', 'error', 'Reparaturprozess konnte nicht gestartet werden.');
                throw $e;
            }

            return $this->reply($base + ['accepted' => true], 202);
        } catch (MaintenanceConflictException) {
            return $this->reply(['error' => 'maintenance_busy'], 409);
        } catch (Throwable $e) {
            $this->logger->error('Paketprüfung oder Reparatur fehlgeschlagen.', ['request_id' => $id, 'exception' => $e]);

            return $this->reply(['error' => 'repair_failed'], 500);
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
