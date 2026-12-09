<?php
namespace server\landcloud\lib;

class LandCloudUpgradeGateway implements UpgradeGateway
{
    private $client;

    public function __construct(LandCloudApiClient $client)
    {
        $this->client = $client;
    }

    public function quote($serviceId, $cores, $memoryGb)
    {
        return $this->client->upgradeQuote($serviceId, $cores, $memoryGb);
    }

    public function upgrade(
        $serviceId,
        $cores,
        $memoryGb,
        $expectedDueCents,
        $confirmForceStop,
        $idempotencyKey
    ) {
        return $this->client->upgradeCompute(
            $serviceId,
            $cores,
            $memoryGb,
            $expectedDueCents,
            $confirmForceStop,
            $idempotencyKey
        );
    }

    public function service($serviceId)
    {
        return $this->client->service($serviceId);
    }

    public function task($taskId)
    {
        return $this->client->task($taskId);
    }
}
