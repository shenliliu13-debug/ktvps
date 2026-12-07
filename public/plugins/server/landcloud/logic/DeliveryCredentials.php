<?php
namespace server\landcloud\logic;

/** Parses the structured connection data returned in a delivery note. */
final class DeliveryCredentials
{
    public static function fromNote($note)
    {
        $note = (string)$note;
        if (strlen($note) > 4000) {
            throw new \DomainException('交付说明格式异常');
        }

        $host = '';
        if (preg_match('/\bHost\s*:\s*([^\s;,]+)/i', $note, $match)
            && filter_var($match[1], FILTER_VALIDATE_IP)) {
            $host = $match[1];
        }

        $username = '';
        if (preg_match('/\b(?:user|username)\s*:\s*([^\s;,]+)/i', $note, $match)
            && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $match[1])) {
            $username = $match[1];
        }

        $port = 0;
        if (preg_match(
            '/\bSSH(?:\s*(?:端口|port))?\s*[:：=]\s*([0-9]{1,5})\b/iu',
            $note,
            $match
        )) {
            $candidate = (int)$match[1];
            if ($candidate >= 1 && $candidate <= 65535) {
                $port = $candidate;
            }
        }

        return [
            'host' => $host,
            'username' => $username,
            'port' => $port,
        ];
    }
}
