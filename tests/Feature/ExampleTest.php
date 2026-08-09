<?php

it('serves the application root', function () {
    $this->get('/')->assertOk();
});
