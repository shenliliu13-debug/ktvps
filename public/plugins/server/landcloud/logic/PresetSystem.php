<?php
namespace server\landcloud\logic;

/** The single operating system preset exposed by the LandCloud API. */
final class PresetSystem
{
    public const ID = 1;
    public const NAME = 'Debian 13';
    public const GROUP_NAME = 'Linux';
    public const ICON = 'Debian';
    public const OPTION_GROUP = 'Debian';

    public static function image()
    {
        return [
            'id' => self::ID,
            'name' => self::NAME,
            'image_group_id' => 1,
            'image_group_name' => self::GROUP_NAME,
            'icon' => self::ICON,
        ];
    }
}
