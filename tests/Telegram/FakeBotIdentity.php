<?php

namespace App\Tests\Telegram;

/**
 * A getMe answer shaped like the real one. Nutgram 4.53 hydrates getMe into BotFullInfo,
 * whose capability flags are required, so a bare id/username answer no longer parses.
 */
final class FakeBotIdentity
{
    public static function getMe(): array
    {
        return [
            'id' => 42,
            'is_bot' => true,
            'first_name' => 'City Park',
            'username' => 'che_city_park_bot',
            'can_join_groups' => true,
            'can_read_all_group_messages' => false,
            'supports_inline_queries' => false,
            'needs_inline_query_location' => false,
            'supports_guest_queries' => false,
            'can_connect_to_business' => false,
            'has_main_web_app' => false,
            'has_topics_enabled' => false,
            'has_topic_sidebar' => false,
            'allows_users_to_create_topics' => false,
            'can_manage_bots' => false,
            'supports_join_request_queries' => false,
        ];
    }
}
