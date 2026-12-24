<?php
declare(strict_types=1);

require_once __DIR__.'/../../lib/ApiResponse.php';
try {
    require_once __DIR__.'/../../lib/BillingAccountRequest.php';
    [$pdo,$user,$account,$method] = BillingAccountRequest::initialize();
    if ($method==='GET') {
        if ($_GET !== []) throw new InvalidArgumentException('Unexpected parameter');
        ApiResponse::success(['subscription'=>BillingAccountRequest::view($pdo,$account),'account_id'=>$account['id']]);
    }
    $input=ApiRequest::json();
    $action=$input['action']??null;
    if (!in_array($action,['refresh','checkout','portal'],true)
        || array_diff(array_keys($input),$action==='checkout'?['action','request_id']:['action'])!==[]) {
        throw new InvalidArgumentException('Invalid billing action');
    }
    if ($action==='checkout' && (!is_string($input['request_id']??null)
        || !preg_match('/^[A-Za-z0-9_-]{16,100}$/D',$input['request_id']))) {
        throw new InvalidArgumentException('Invalid checkout request');
    }
    RateLimiter::enforceAndRegister('billing.account.'.$action,$action==='refresh'?40:10,300,$pdo,(int)$user['id']);
    $client=BillingAccountRequest::client();
    if ($action==='refresh') {
        $result=BillingAccountRequest::refresh($pdo,$account,$client);
        if ($result['quarantined']) ApiResponse::error('BILLING_QUARANTINED','Billing snapshot requires review.',409);
        ApiResponse::success(['subscription'=>BillingAccountRequest::view($pdo,$account),'account_id'=>$account['id']]);
    }
    // Read confirmed state again just before opening a Stripe session. The
    // central service enforces duplicate subscription/session constraints.
    $view=BillingAccountRequest::view($pdo,$account);
    AccountAuthorization::requireOwner($pdo,(int)$user['id'],$account['id'],false,(string)$user['session_version']);
    if ($action==='checkout') {
        if (!$view['can_checkout']) ApiResponse::error('CHECKOUT_CONFLICT','Checkout not available.',409);
        $checkout=$client->createCheckout($account['uuid'],$input['request_id']);
        if (!str_starts_with($checkout['session_id'],'cs_test_')) {
            throw new RuntimeException('Checkout is not a test session',502);
        }
        ApiResponse::success(['url'=>$checkout['url']]);
    }
    if (!$view['can_portal']) ApiResponse::error('PORTAL_UNAVAILABLE','No confirmed billing customer.',409);
    $portal=$client->createPortal($account['uuid']);
    ApiResponse::success(['url'=>$portal['url']]);
} catch (InvalidArgumentException $e) {
    ApiResponse::error('INVALID_REQUEST','Invalid billing request.',400);
} catch (DomainException $e) {
    ApiResponse::error('ACCESS_DENIED','Billing access denied or snapshot rejected.',403);
} catch (Throwable $e) {
    $code=(int)$e->getCode();
    if ($code===409) ApiResponse::error('BILLING_CONFLICT','A billing operation or checkout already exists.',409);
    if ($code===429) ApiResponse::error('RATE_LIMITED','Try again later.',429);
    error_log('Local billing account operation failed.');
    ApiResponse::error('BILLING_UNAVAILABLE','Billing unavailable; confirmed access is not changed by a failed connection.',503);
}
