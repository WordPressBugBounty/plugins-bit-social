<?php

namespace BitApps\Social\HTTP\Controllers;

use BitApps\Social\Config;
use BitApps\Social\Deps\BitApps\WPKit\Helpers\Arr;
use BitApps\Social\Deps\BitApps\WPKit\Hooks\Hooks;
use BitApps\Social\Deps\BitApps\WPKit\Http\Client\HttpClient;
use BitApps\Social\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\Social\Deps\BitApps\WPKit\Http\Response;
use BitApps\Social\HTTP\Services\AutoPost\AutoPostRuleService;
use BitApps\Social\Model\Account;
use BitApps\Social\Model\Group;
use BitApps\Social\Model\Schedule;
use BitApps\Social\Utils\Hash;
use BitApps\Social\Utils\Rows;
use Exception;

class AccountController
{
    private $httpHandler;

    public function __construct()
    {
        $this->httpHandler = new HttpClient();
    }

    public function index(Request $request)
    {
        $validatedData = (object) $request->validate([
            'search' => ['nullable', 'string'],
            'type'   => ['nullable', 'string'],
            'value'  => ['nullable', 'string'],
        ]);

        $search = $validatedData->search ?? null;
        $type = $validatedData->type ?? null;
        $value = $validatedData->value ?? null;

        if (!empty($search)) {
            $accountModel = Account::where('account_name', 'like', "%{$search}%");
        }
        if (!empty($type) && $type === 'platform' && $value !== 'all') {
            $accountModel = Account::where('platform', $value);
        }

        if (!isset($accountModel)) {
            $accountModel = new Account();
        }

        // ✅ Only include DEFAULT and CUSTOM account types
        $accountModel->whereIn('account_type', [
            Account::accountType['DEFAULT'],
            Account::accountType['CUSTOM'],
        ]);

        $allPageAndGroup = $accountModel->get(['id', 'account_id', 'details', 'platform', 'account_type', 'status', 'created_at', 'updated_at']);

        // Pro drops accounts the current user's role isn't permitted on (per-account
        // permissions), so a restricted account is invisible to users who cannot
        // publish through it — on the Accounts page and in every picker built from
        // this list. Free leaves the list untouched.
        // Pass a plain array. Pro's filter tests for an array, and a Pro
        // release older than this Free hands any other value back unfiltered.
        $allPageAndGroup = Hooks::applyFilter(Config::withPrefix('accounts_list'), Rows::toList($allPageAndGroup));

        return Response::success($allPageAndGroup);
    }

    public function store(Request $request)
    {
        // Connecting/adding an account is an admin task, matching the admin-only
        // account-permission and roles management: a non-admin role granted
        // plugin access operates content but does not provision new connections.
        if (!current_user_can('manage_options')) {
            return Response::error(['message' => __('You are not permitted to connect accounts.', 'bit-social')])->httpStatus(403);
        }

        $accountData = $request->accountData;

        // Upsert: reconnecting an existing account refreshes its tokens in
        // place instead of creating a duplicate row (see Account::upsertConnected).
        $res = Account::upsertConnected($accountData);

        return Response::SUCCESS(['account' => $res, 'message' => 'Account connect successfully']);
    }

    public function destroy(Account $account)
    {
        // Managing a connection (connect, disconnect, reconnect, enable/disable)
        // is an admin task, matching store(): a non-admin role granted plugin
        // access publishes through accounts but never provisions or removes them.
        if (!current_user_can('manage_options')) {
            return Response::error(['message' => __('You are not permitted to delete accounts.', 'bit-social')])->httpStatus(403);
        }

        // Route binding fills in the key alone, which is enough to delete the
        // row. delete() on a row that is gone has no WHERE clause, so stop here.
        if (!$account->exists()) {
            return Response::error(__('The account does not exist.', 'bit-social'))->httpStatus(404);
        }

        $scheduleIds = $this->findScheduleByAccountId($account->id);

        if (!empty($scheduleIds)) {
            $this->accountRemoveFromSchedules($account->id, $scheduleIds);
        }

        // Auto post keeps its accounts inside each rule, so the deleted one has
        // to come out of every rule that named it — a leftover id would keep
        // counting towards the rule's account total and could be re-matched if
        // the id is ever handed to another connection.
        $autoPostSettings = Config::getOption('auto_post_settings');

        if (\is_array($autoPostSettings)) {
            $withoutAccount = AutoPostRuleService::removeAccount($autoPostSettings, $account->id);

            if ($withoutAccount !== $autoPostSettings) {
                Config::updateOption('auto_post_settings', $withoutAccount);
            }
        }

        $accountId = $account->id;
        $account->delete();

        // Lets pro clean up per-account data (e.g. role permissions).
        Hooks::doAction(Config::withPrefix('account_deleted'), $accountId);

        return Response::success('Accounts deleted');
    }

    public function updateStatus(Request $request, Account $account)
    {
        // Enabling/disabling an account takes it out of auto-post, scheduling and
        // sharing for everyone, so it is admin-only like the rest of connection
        // management (see store/destroy).
        if (!current_user_can('manage_options')) {
            return Response::error(['message' => __('You are not permitted to change account status.', 'bit-social')])->httpStatus(403);
        }

        // Route binding fills in the key alone, so the row itself is read here.
        $account = Account::findOne(['id' => $account->id]);

        if (!$account) {
            return Response::error(__('The account does not exist.', 'bit-social'))->httpStatus(404);
        }

        $validatedData = (object) $request->validate([
            'status' => ['nullable', 'integer']
        ]);

        $account->update(['status' => $validatedData->status]);
        if ($account->save()) {
            return Response::success('Account status updated');
        }

        return Response::error('Account status update failed');
    }

    public static function isExists($id)
    {
        return Account::findOne(['id' => $id, 'status' => Account::ACCOUNT_STATUS['active']]);
    }

    public function accountRemoveFromGroup($id, $value)
    {
        $group = Group::findOne(['id' => $id]);
        $groupAccountIds = explode(',', $group->account_ids);
        if (($key = array_search($value, $groupAccountIds)) !== false) {
            unset($groupAccountIds[$key]);
        }
        $updateAccountId = implode(', ', $groupAccountIds);
        $group->account_ids = $updateAccountId;

        return $group->save();
    }

    public function findScheduleByAccountId($accountId)
    {
        $schedules = Schedule::get(['id', 'config']);
        $schedulesIds = [];

        foreach ($schedules as $schedule) {
            $accountIds = isset($schedule->config['accounts']['accountIds'])
                ? $schedule->config['accounts']['accountIds']
                : [];

            if (\in_array($accountId, $accountIds)) {
                $schedulesIds[] = $schedule->id;
            }
        }

        return $schedulesIds;
    }

    public function accountRemoveFromSchedules($accountId, $scheduleIds)
    {
        $table = Config::withDBPrefix('schedules');
        $cases = [];
        $ids = [];
        $placeholders = '';
        $variables = '';

        if (\count($scheduleIds) >= 1) {
            // get() hands back a Collection, and end() needs a real array, so
            // take the list once and mark the last row by its position.
            $schedules = Schedule::whereIn('id', $scheduleIds)->get()->all();
            $lastIndex = \count($schedules) - 1;

            foreach ($schedules as $index => $schedule) {
                $scheduleConfig = $schedule['config'];
                $scheduleConfig['accounts']['accountIds'] = array_values(
                    array_diff($scheduleConfig['accounts']['accountIds'], [$accountId])
                );

                $cases[] = 'WHEN id = %d THEN %s';
                $ids[] = $schedule->id;
                $placeholders .= '%d';
                $variables .= $schedule->id . '${bs}' . json_encode($scheduleConfig);

                if ($index !== $lastIndex) {
                    $variables .= '${bs}';
                    $placeholders .= ',';
                }
            }

            $values = array_merge(explode('${bs}', $variables), $ids);
            $cases = implode(' ', $cases);

            $query = "UPDATE {$table} SET config = CASE {$cases} END WHERE id IN ({$placeholders})";

            return Schedule::raw($query, $values);
        }
    }

    public function accountPlatform(Request $request)
    {
        $arr = new Arr();

        $accountIds = $request->ids;
        if (\count($accountIds) >= 1) {
            $platformName = Account::select(['platform'])->whereIn('id', $accountIds)->get();
            $arrayPluck = $arr->pluck($platformName, 'platform');
            $result = array_values(array_unique($arrayPluck));

            if (\count($result) > 1) {
                array_unshift($result, 'all');
            }
            if (\count($platformName) > 0) {
                return Response::success($result);
            }
        }

        return Response::success([]);
    }

    public function activeAccounts()
    {
        $activeAccounts = Account::where('status', Account::ACCOUNT_STATUS['active'])->whereIn('account_type', [
            Account::accountType['DEFAULT'],
            Account::accountType['CUSTOM'],
        ])->get(['id', 'details', 'platform', 'account_type', 'status']);

        // Pro drops accounts the current user's role isn't permitted on
        // (per-account permissions), so restricted accounts never appear in
        // the Share Now / Schedules / Auto Post pickers for that user.
        // Pass a plain array. Pro's filter tests for an array, and a Pro
        // release older than this Free hands any other value back unfiltered.
        $activeAccounts = Hooks::applyFilter(Config::withPrefix('active_accounts'), Rows::toList($activeAccounts));

        return Response::success($activeAccounts);
    }

    public function platformsCredentials()
    {
        $platformsCredentialsUrl = 'https://auth-apps.bitapps.pro/apps/all';
        $headers = [
            'Content-Type' => 'application/json',
        ];
        $platformsCredentials = $this->httpHandler->request($platformsCredentialsUrl, 'GET', [], $headers);

        if ($platformsCredentials->clientInfo) {
            return Response::success($platformsCredentials);
        }

        return Response::error(['data' => null,  'message' => 'Data not found']);
    }

    public function getAIPlatformAccounts()
    {
        $accounts = Account::where('account_type', Account::accountType['AI_PLATFORM'])
            ->get(['id', 'platform', 'details']);

        if (\count($accounts) === 0) {
            return [];
        }

        $aiPlatformAccounts = [];

        foreach ($accounts as $account) {
            try {
                $accountDetails = $account->details;

                $decryptedKey = Hash::decrypt($accountDetails->key);
            } catch (Exception $e) {
                $decryptedKey = null;
            }

            $maskedKey = $decryptedKey ? $this->maskKey($decryptedKey) : null;

            $aiPlatformAccounts[] = [
                'id'       => $account->id,
                'platform' => $account->platform,
                'key'      => $maskedKey,
            ];
        }

        return $aiPlatformAccounts;
    }

    private function maskKey(string $key): string
    {
        $length = \strlen($key);

        if ($length <= 6) {
            // If key too short, just pad to 16 with '*'
            return str_pad($key, 16, '*');
        }

        $start = substr($key, 0, 6);
        $end = substr($key, -4);

        // Fill the middle with '*' so total length = 16
        $maskedLength = 16 - (\strlen($start) + \strlen($end));
        if ($maskedLength < 0) {
            $maskedLength = 0;
        }

        $maskedMiddle = str_repeat('*', $maskedLength);

        return $start . $maskedMiddle . $end;
    }
}
