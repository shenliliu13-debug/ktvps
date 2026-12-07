<?php
namespace server\landcloud\lib;

/** Minimal upstream contract required by the native renewal worker. */
interface RenewalGateway
{
    public function renew($serviceId, $idempotencyKey);

    public function service($serviceId);

    public function task($taskId);
}
