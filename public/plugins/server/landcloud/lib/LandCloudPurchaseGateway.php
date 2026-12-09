<?php
namespace server\landcloud\lib;

class LandCloudPurchaseGateway implements PurchaseGateway
{
    private $client;

    public function __construct(LandCloudApiClient $client)
    {
        $this->client = $client;
    }

    public function quote($planId)
    {
        $terms = $this->client->terms();
        $matched = null;
        foreach ($this->client->plans() as $plan) {
            if ($plan['id'] === $planId) {
                $matched = $plan;
                break;
            }
        }
        if ($matched === null) {
            throw new \DomainException('上游套餐已下架');
        }
        return [
            'plan' => $matched,
            'terms_version' => $terms['version'],
        ];
    }

    public function createOrder(array $snapshot, $idempotencyKey)
    {
        $computePreset = isset($snapshot['compute_preset']) ? $snapshot['compute_preset'] : null;
        if ($computePreset !== null) {
            if (!is_array($computePreset)
                || !isset($computePreset['id'], $computePreset['period_cents'])
                || !is_string($computePreset['id'])) {
                throw new \DomainException('购买时配置快照无效');
            }
            $matched = null;
            $available = $snapshot['plan']['compute_presets'] ?? [];
            if (is_array($available)) {
                foreach ($available as $candidate) {
                    if (is_array($candidate)
                        && (string)($candidate['id'] ?? '') === $computePreset['id']) {
                        $matched = $candidate;
                        break;
                    }
                }
            }
            if ($matched === null
                || (int)($matched['period_cents'] ?? -1) !== (int)$computePreset['period_cents']
                || (int)($matched['cores'] ?? -1) !== (int)($computePreset['cores'] ?? -2)
                || (int)($matched['memory_gb'] ?? -1) !== (int)($computePreset['memory_gb'] ?? -2)) {
                throw new \DomainException('购买时配置已变化，请重新查询');
            }
            $computePreset = $matched;
        }
        return $this->client->createOrder(
            $snapshot['plan_id'],
            $snapshot['plan']['quote'],
            $snapshot['terms_version'],
            $idempotencyKey,
            $computePreset
        );
    }

    public function order($orderId)
    {
        return $this->client->order($orderId);
    }

    public function service($serviceId)
    {
        return $this->client->service($serviceId);
    }

    public function task($taskId)
    {
        return $this->client->task($taskId);
    }

    public function credentials($serviceId)
    {
        return $this->client->credentials($serviceId);
    }
}
