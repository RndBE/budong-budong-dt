<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Name
    |--------------------------------------------------------------------------
    | What the assistant is called on screen and in its own answers.
    */

    'name' => env('ASSISTANT_NAME', 'Asisten Budong'),

    /*
    |--------------------------------------------------------------------------
    | Who answers
    |--------------------------------------------------------------------------
    | `model` sends the question to a language model that reads the dam through
    | the toolbox. `local` answers with the built-in analyst: rules and
    | statistics over the same toolbox, no network. `auto` uses the model once
    | the three settings below are filled in, and falls back to the analyst when
    | the model cannot be reached — a demo in the control room should not die
    | with the site's internet connection.
    */

    'driver' => env('ASSISTANT_DRIVER', 'auto'),

    'model' => [
        // Any endpoint that speaks the OpenAI chat-completions protocol,
        // without the trailing `/chat/completions`.
        'base_url' => env('ASSISTANT_BASE_URL'),
        'api_key' => env('ASSISTANT_API_KEY'),
        'name' => env('ASSISTANT_MODEL'),
        'max_tokens' => (int) env('ASSISTANT_MAX_TOKENS', 4096),
        // Only sent for questions that need reasoning, to models that take it.
        'reasoning' => env('ASSISTANT_REASONING', 'high'),
        // Seconds for a whole answer, tools included. Keep it under the limit
        // of the web server, which ends the request and loses what was said.
        'timeout' => (int) env('ASSISTANT_TIMEOUT', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Are the readings simulated?
    |--------------------------------------------------------------------------
    | True while `telemetry:simulate` is what fills `sensor_readings`. The
    | assistant does not repeat it in every answer, but somebody who asks
    | whether the figures come from the field gets a straight reply. Set it to
    | false on the day real loggers start posting.
    */

    'simulated' => (bool) env('ASSISTANT_DATA_SIMULATED', true),

    /*
    |--------------------------------------------------------------------------
    | Questions per account
    |--------------------------------------------------------------------------
    */

    'limit' => [
        'questions' => 30,
        'minutes' => 10,
        // Answers written at the same time. Each one holds a worker, and the
        // loggers post to the same workers.
        'at_once' => 3,
    ],

];
