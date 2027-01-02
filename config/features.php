<?php

return [
    /*
     * Every message in the bell also has an email. Sending them needs a queue worker and a mail provider.
     */
    'emails' => (bool) env('FEATURE_EMAILS', false),
];
