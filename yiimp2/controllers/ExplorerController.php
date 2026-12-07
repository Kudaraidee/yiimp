<?php

namespace app\controllers;

use Yii;
use yii\base\InlineAction;
use yii\web\Controller;
use app\components\rpc\WalletRPC;
use app\services\ExplorerDataService;

use app\models\Coins;

class ExplorerController extends BaseController
{
	public $defaultAction='index';

	// gethexparam() rejects the 0x prefix used by Ethereum block/tx hashes.
	private function explorerHexParam(string $name): string
	{
		$v = Yii::$app->YiimpUtils->getparam($name, '');
		if (is_string($v) && preg_match('/^0x[0-9a-fA-F]+$/', $v)) return $v;
		return (string) Yii::$app->YiimpUtils->gethexparam($name);
	}

	// Explorer search forms are read-only legacy POST forms without CSRF tokens.
	public $enableCsrfValidation = false;

	/////////////////////////////////////////////////
	// dynamic reroute action on coin symbol
	public function createAction($id)
	{
		if ($id === '') {
			$id = $this->defaultAction;
		}
		$actionMap = $this->actions();
		if (isset($actionMap[$id])) {
			return Yii::createObject($actionMap[$id], [$id, $this]);
		}

		$request = Yii::$app->getRequest();
		$hasIdParam = $request->getQueryParam('id') !== null;
		if (strlen($id) <= 10) {
			$coin = Coins::findOne(['symbol' => strtoupper($id)]);
			if (!$coin && ctype_digit($id)) {
				$coin = Coins::findOne((int) $id);
			}

			$isAdmin = !Yii::$app->user->isGuest && (Yii::$app->user->identity?->is_admin ?? false);
			// Explicit ?id=N must still work with symbol routes: /explorer/LRS?id=7.
			if ($coin && ($coin->visible || $isAdmin || $hasIdParam)) {
				$query = $request->getQueryParams();
				if ($request->getIsPost()) {
					// Mirror the Yii1 controller: POST searches redirect through
					// actionSearch() so the coin is retained in the URL.
					$key = $coin->visible ? 'SYM' : 'id';
					$query[$key] = $coin->visible ? $coin->symbol : $coin->id;
					$id = 'search';
				} else {
					// Keep the symbol and id in sync, even on legacy URLs.
					$query['id'] = $coin->id;
					$id = $this->defaultAction;
				}
				$request->setQueryParams($query);
			}
		}
		if (preg_match('/^(?:[a-z0-9_]+-)*[a-z0-9_]+$/', $id)) {
			$methodName = 'action' . str_replace(' ', '', ucwords(str_replace('-', ' ', $id)));
			if (method_exists($this, $methodName)) {
				$method = new \ReflectionMethod($this, $methodName);
				if ($method->isPublic() && $method->getName() === $methodName) {
					return new InlineAction($id, $this, $methodName);
				}
			}
		}

		return null;
	}
	/////////////////////////////////////////////////

	// Hide coin id from explorer links... created by createUrl()
	public function createUrl($route,$params=array(),$ampersand='&')
	{
		if ($route == '/explorer' && isset($params['id'])) {
			$coin = Coins::findOne((int) $params['id']);
			if ($coin && $coin->visible && !is_numeric($coin->symbol)) {
				unset($params['id']);
				$route = '/explorer/'.$coin->symbol.'?'.http_build_query($params,'',$ampersand);
				$params = array();
			}
		}
		return parent::createUrl($route, $params, $ampersand);
	}

	/////////////////////////////////////////////////

	public function actionIndex()
	{
		$coin = Coins::findOne((int) Yii::$app->request->getQueryParam('id'));
		if (!$coin) return $this->render('index');
		$data = ['kind' => 'overview', 'summary' => null, 'blocks' => [], 'message' => null];
		if ($coin->no_explorer) {
			$data['message'] = 'The local explorer is disabled for this coin.';
			return $this->render('modern', ['coin' => $coin, 'data' => $data]);
		}
		$service = new ExplorerDataService($coin);
		$data['summary'] = $service->summary();
		if (!$data['summary']['online']) {
			Yii::$app->response->statusCode = 503;
			$data['message'] = 'The node is temporarily unavailable. Please try again shortly.';
			return $this->render('modern', ['coin' => $coin, 'data' => $data]);
		}
		try {
			$query = [];
			foreach (['q', 'height', 'hash', 'txid', 'start', 'txpage', 'block'] as $key) {
				$value = Yii::$app->request->getQueryParam($key, '');
				if (!is_scalar($value) || strlen((string) $value) > 128) throw new \InvalidArgumentException('Invalid explorer search.');
				$query[$key] = trim((string) $value);
			}
			$search = $query['q'];
			if ($search !== '') {
				if (preg_match('/^\d{1,12}$/D', $search)) $query['height'] = $search;
				elseif (ExplorerDataService::validHash($search)) $query['hash'] = $search;
				else throw new \InvalidArgumentException('Enter a block height, block hash or transaction ID.');
			}
			if ($query['height'] !== '') {
				if (!preg_match('/^\d{1,12}$/D', $query['height'])) throw new \InvalidArgumentException('Invalid block height.');
				$query['hash'] = $service->hashAt((int) $query['height']) ?: '';
				if ($query['hash'] === '') throw new \OutOfBoundsException('Block not found on this node.');
			}
			if ($query['txid'] !== '') {
				if (!ExplorerDataService::validHash($query['txid'])) throw new \InvalidArgumentException('Invalid transaction ID.');
				if ($query['block'] !== '' && !ExplorerDataService::validHash($query['block'])) throw new \InvalidArgumentException('Invalid block hash.');
				$data['transaction'] = $service->transaction($query['txid'], $query['block']);
				$data['kind'] = 'transaction';
				if ($data['transaction'] === false) throw new \OutOfBoundsException('Transaction not found or not indexed by this node.');
			} elseif ($query['hash'] !== '') {
				if (!ExplorerDataService::validHash($query['hash'])) throw new \InvalidArgumentException('Invalid block hash.');
				$data['block'] = $service->block($query['hash']);
				$data['kind'] = 'block';
				if ($data['block'] === false && $search !== '' && ExplorerDataService::validHash($search)) {
					$data['transaction'] = $service->transaction($search);
					if ($data['transaction'] !== false) $data['kind'] = 'transaction';
				}
				if ($data['kind'] === 'block' && $data['block'] === false) throw new \OutOfBoundsException('Block or transaction not found on this node.');
			} else {
				if ($query['start'] !== '' && !preg_match('/^\d{1,12}$/D', $query['start'])) throw new \InvalidArgumentException('Invalid page height.');
				$data['start'] = $query['start'] !== '' ? min((int) $query['start'], $data['summary']['height']) : $data['summary']['height'];
				$data['blocks'] = $service->blocks($data['start']);
				if (!$data['blocks']) $data['message'] = 'Block data is not available from this node yet.';
			}
			$data['txpage'] = ctype_digit($query['txpage']) ? min(100000, (int) $query['txpage']) : 0;
		} catch (\InvalidArgumentException | \OutOfBoundsException $e) {
			Yii::$app->response->statusCode = $e instanceof \InvalidArgumentException ? 400 : 404;
			$data['message'] = $e->getMessage();
		}
		return $this->render('modern', ['coin' => $coin, 'data' => $data]);
	}

	// alias...
	public function actionId()
	{
		return $this->actionIndex();
	}

	// redirect POST request with url cleanup...
	public function actionSearch()
	{
		$utils = Yii::$app->YiimpUtils;
		$symbol = $utils->getparam('SYM', '');
		$symbol = is_string($symbol) ? preg_replace('/[^A-Za-z0-9_-]/', '', $symbol) : '';
		$route = $symbol !== '' ? '/explorer/' . $symbol : '/explorer/index';
		$params = [];
		if ($symbol === '') $params['id'] = (int) $utils->getparam('id', 0);
		foreach (['height', 'hash', 'txid', 'q'] as $key) {
			$value = $utils->getparam($key, '');
			if (is_scalar($value) && (string) $value !== '' && strlen((string) $value) <= 128) $params[$key] = (string) $value;
		}
		return $this->redirect($route . ($params ? '?' . http_build_query($params) : ''));
	}

	/**
	 * Difficulty Graph
	 */
	public function actionGraph()
	{
		$id = (int) Yii::$app->getRequest()->getQueryParam('id');
		$coin = Coins::findOne(['id' => $id]);
		if ($coin)
			return $this->renderPartial('graph', array('coin'=>$coin));
		else
			return "[]";
	}

	/**
	 * Public nodes
	 */
	public function actionPeers()
	{
		$id = (int) Yii::$app->getRequest()->getQueryParam('id');
		$coin = Coins::find()->where(['id'=>$id])->one();
		if ($coin)
			return $this->renderPartial('peers', array('coin'=>$coin));
		else
			return $this->goBack();
	}

}
