<?php
namespace app\commands;

use app\services\CentralWalletService;
use app\services\CentralPayoutService;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/** Read-only check: php yii central-wallet/status */
class CentralWalletController extends Controller
{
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
        $failed = false;
        foreach ($ids as $id) {
            try {
                $row = $service->reconcile((int)$id);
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
