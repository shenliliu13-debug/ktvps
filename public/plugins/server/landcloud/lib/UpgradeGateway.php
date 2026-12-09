<?php
namespace server\landcloud\lib;

interface UpgradeGateway
{
    public function quote($serviceId, $cores, $memoryGb);

    public function upgrade(
        $serviceId,
        $cores,
        $memoryGb,
        $expectedDueCents,
        $confirmForceStop,
        $idempotencyKey
    );

    public function service($serviceId);

    public function task($taskId);
}
