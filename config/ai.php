<?php

/*
| AI (SC-4): the platform's one door to a language model. The key is the
| platform's (env); which model a company uses and how many calls a month
| are rules of the AI assistant module (ai_assistant.model, .monthly_calls).
*/

return [
    'api_key' => env('ANTHROPIC_API_KEY'),
    // Rule ai_assistant.model picks one of these names.
    'models' => [
        'haiku' => env('AI_MODEL_HAIKU', 'claude-haiku-5-5'),
        'sonnet' => env('AI_MODEL_SONNET', 'claude-sonnet-5-5'),
    ],
    // Seconds to wait; past it the caller goes on without AI (a customer is waiting in Messenger).
    'timeout' => (int) env('AI_TIMEOUT', 8),
    // A reading of one message is short JSON.
    'max_tokens' => 1024,
    // VB-4: the module Studio's AI draft (the platform's own tool, not a company's AI
    // assistant): a whole blueprint is long, so a bigger model, more tokens and more time.
    'studio' => [
        'model' => env('AI_STUDIO_MODEL', 'sonnet'),
        'max_tokens' => (int) env('AI_STUDIO_MAX_TOKENS', 8000),
        'timeout' => (int) env('AI_STUDIO_TIMEOUT', 90),
        // Drafts one Studio user may ask for in an hour.
        'per_hour' => (int) env('AI_STUDIO_PER_HOUR', 10),
        // Longest description accepted (characters).
        'max_chars' => 4000,
    ],
];
