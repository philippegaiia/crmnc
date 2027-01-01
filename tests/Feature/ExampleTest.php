<?php

test('returns a successful response', function () {
    $this->followingRedirects()->get('/')->assertOk();
});
