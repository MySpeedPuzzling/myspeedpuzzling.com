<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Value\LiveVideoRole;

/**
 * The one PHP definition of the RealtimeKit presets (docs/features/online-competitions/venue.md §2.3) - the console
 * command `myspeedpuzzling:live-video:roles` (SyncLiveVideoRoles) creates the missing ones and brings the others back to
 * this. What a role may publish is all RealtimeKit enforces (§2.1: anybody may subscribe to anybody): no chat, polls,
 * plugins, recording, live stream, waiting room or stage, names not editable.
 */
final readonly class LiveVideoRoles
{
    private const string ALLOWED = 'ALLOWED';
    private const string NOT_ALLOWED = 'NOT_ALLOWED';

    /**
     * @return array<string, mixed> the whole preset, as RealtimeKit's POST / PATCH `/presets` take it
     */
    public static function definition(LiveVideoRole $role): array
    {
        [$video, $audio, $screen] = match ($role) {
            LiveVideoRole::Puzzler => [self::ALLOWED, self::ALLOWED, self::NOT_ALLOWED],
            LiveVideoRole::Host => [self::ALLOWED, self::ALLOWED, self::ALLOWED],
            LiveVideoRole::Viewer => [self::NOT_ALLOWED, self::NOT_ALLOWED, self::NOT_ALLOWED],
        };
        $host = $role === LiveVideoRole::Host;

        return [
            'name' => $role->value,
            'config' => [
                'view_type' => 'GROUP_CALL',
                'media' => [
                    'video' => ['quality' => 'hd', 'frame_rate' => 24, 'simulcast' => true],
                    'screenshare' => ['quality' => 'hd', 'frame_rate' => 5],
                    'audio' => ['enable_high_bitrate' => false, 'enable_stereo' => false],
                ],
                // Sizes only the SDK's own grid modes - our pages subscribe in MANUAL mode (§2.1: not a limit there)
                'max_video_streams' => ['mobile' => 9, 'desktop' => 16],
                'max_screenshare_count' => 2,
            ],
            'permissions' => [
                'accept_waiting_requests' => false,
                'can_accept_production_requests' => false,
                'can_edit_display_name' => false,
                'can_edit_meeting_title' => false,
                'can_spotlight' => false,
                'is_recorder' => false,
                'recorder_type' => 'NONE',
                'disable_participant_audio' => $host,
                'disable_participant_screensharing' => $host,
                'disable_participant_video' => $host,
                'kick_participant' => false,
                'pin_participant' => false,
                'can_record' => false,
                'can_livestream' => false,
                'waiting_room_type' => 'SKIP',
                'plugins' => ['can_close' => false, 'can_start' => false, 'can_edit_config' => false, 'config' => (object) []],
                'connected_meetings' => [
                    'can_alter_connected_meetings' => false,
                    'can_switch_connected_meetings' => false,
                    'can_switch_to_parent_meeting' => false,
                ],
                'polls' => ['can_create' => false, 'can_vote' => false, 'can_view' => false],
                'media' => [
                    'video' => ['can_produce' => $video],
                    'audio' => ['can_produce' => $audio],
                    'screenshare' => ['can_produce' => $screen],
                ],
                'chat' => [
                    'public' => ['can_send' => false, 'text' => false, 'files' => false],
                    'private' => ['can_send' => false, 'can_receive' => false, 'text' => false, 'files' => false],
                ],
                'hidden_participant' => $role === LiveVideoRole::Viewer,
                'show_participant_list' => true,
                'can_change_participant_permissions' => false,
                'stage_enabled' => false,
                'stage_access' => self::NOT_ALLOWED,
                'transcription_enabled' => false,
            ],
            'ui' => [
                'design_tokens' => [
                    'border_radius' => 'rounded',
                    'border_width' => 'thin',
                    'spacing_base' => 4,
                    'theme' => 'dark',
                    'colors' => [
                        'brand' => ['300' => '#d84a4a', '400' => '#e05353', '500' => '#fe4042', '600' => '#ff5c5e', '700' => '#ff7b7c'],
                        'background' => ['600' => '#222222', '700' => '#1f1f1f', '800' => '#1b1b1b', '900' => '#181818', '1000' => '#141414'],
                        'danger' => '#FF2D2D',
                        'text' => '#EEEEEE',
                        'text_on_brand' => '#EEEEEE',
                        'success' => '#62A504',
                        'video_bg' => '#191919',
                        'warning' => '#FFCD07',
                    ],
                    'logo' => '',
                ],
                'config_diff' => (object) [],
            ],
        ];
    }
}
