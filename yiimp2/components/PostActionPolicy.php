<?php
namespace app\components;

/** Cookie-authenticated mutations. GET remains available for edit/confirmation pages. */
final class PostActionPolicy
{
    public const ACTIONS = [
        'admin' => [
            'logout', 'central_payout', 'clearearnings', 'cancel-user-payment', 'cancel-users-payment',
            'balance-update', 'deleteexchangedeposit', 'clearmarket', 'clearorder', 'updateprice',
            'checkblocks', 'payuserscoin', 'coinpeer-remove', 'coinpeer-add',
            'loguser', 'blockuser', 'unblockuser', 'banuser', 'stopcoin',
            'coinwallet-setauto', 'coinwallet-unsetauto', 'cointrigger-enable', 'cointrigger-reset',
            'cointrigger-del', 'cointrigger-add', 'bookmark-del', 'bookmark-send', 'benchdel',
        ],
        'market' => ['enable', 'delete', 'sellto'],
        'nicehash' => ['start', 'stop'],
        'renting' => ['create', 'logout', 'jobs_stop', 'jobs_start', 'jobs_startall', 'jobs_stopall',
            'order-delete', 'order-save', 'reset-spent', 'withdraw'],
    ];

    public static function verbs(string $controller): array
    {
        return array_fill_keys(self::ACTIONS[$controller] ?? [], ['POST']);
    }

    public static function routes(): array
    {
        $routes = [];
        foreach (self::ACTIONS as $controller => $actions) {
            foreach ($actions as $action) $routes[] = $controller . '/' . $action;
        }
        return $routes;
    }
}
