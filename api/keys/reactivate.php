<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Reactivation
 *
 ************************************************************************/

require_once __DIR__ . '/../../lib/ApiKeyStatusRequest.php';

ApiKeyStatusRequest::handle('reactivate');