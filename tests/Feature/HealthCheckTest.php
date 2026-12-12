<?php

declare(strict_types=1);

it('answers the health check without authentication', function () {
    $this->get('/up')->assertOk();
});
