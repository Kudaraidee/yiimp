<?php
namespace app\commands;

use app\services\CentralWalletService;
use app\services\CentralPayoutService;
use app\services\CentralPayoutAutomationService;
use app\services\CentralBatchPayoutService;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/** Read-only check: php yii central-wallet/status */
class CentralWalletController extends Controller
{
    public bool $execute = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'run' ? ['execute'] : []);
    }

    /** Defaults to a read-only plan; the scheduler explicitly opts into execution. */
    public function actionRun(): int
    {
        $service = new CentralPayoutAutomationService();
        if (!$this->execute) {
            $this->stdout(json_encode($service->plan(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::OK;
        }
        $result = $service->run();
        $this->stdout($result['state'] . ': ' . $result['message'] .
            (!empty($result['intent']['id']) ? ' (#' . $result['intent']['id'] . ')' : '') . "\n");
        return in_array($result['state'], ['blocked','review'], true) ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $status = (new CentralWalletService())->status();
        $this->stdout(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $status['online'] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /** Verify already submitted hashes and settle confirmed receipts. Never sends funds. */
    public function actionReconcile(): int
    {
        $ids = Yii::$app->db->createCommand("SELECT id FROM central_wallet_payouts WHERE status IN ('signed','submitted') ORDER BY id LIMIT 25")->queryColumn();
        $service = new CentralPayoutService();
        $batches = new CentralBatchPayoutService();
        $failed = false;
        foreach ($ids as $id) {
            try {
                $row = $batches->isBatch((int)$id) ? $batches->reconcile((int)$id) : $service->reconcile((int)$id);
                $this->stdout('#' . $row['id'] . ': ' . $row['status'] . ' (' . $row['confirmations'] . "/12)\n");
            } catch (\Throwable $e) {
                $failed = true;
                Yii::warning($e->getMessage(), __METHOD__);
                $this->stderr('#' . (int)$id . ": verification unavailable; reservation retained\n");
            }
        }
        return $failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }
}
