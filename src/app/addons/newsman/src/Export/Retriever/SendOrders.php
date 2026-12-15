<?php

namespace Tygh\Addons\Newsman\Export\Retriever;

use Tygh\Addons\Newsman\Action\Order\StatusMapper;
use Tygh\Addons\Newsman\Config;
use Tygh\Addons\Newsman\Export\AbstractRetriever;
use Tygh\Addons\Newsman\Logger;
use Tygh\Addons\Newsman\Service\Remarketing\SaveOrders;

class SendOrders extends AbstractRetriever
{
    const DEFAULT_PAGE_SIZE = 200;

    /**
     * Orders sent to NewsMAN in one remarketing.saveOrders call
     */
    const BATCH_SIZE = 1000;

    /**
     * Orders read from the database at a time (the orders of a call are read in pages, to keep memory low)
     */
    const READ_PAGE_SIZE = 200;

    /**
     * Calls to remarketing.saveOrders allowed in RATE_LIMIT_SECONDS, for each NewsMAN account.
     * NewsMAN allows 30 calls a minute to remarketing.saveOrders and remarketing.saveOrdersFromXML together.
     */
    const RATE_LIMIT_CALLS = 20;

    /**
     * Window of the rate limit, in seconds
     */
    const RATE_LIMIT_SECONDS = 60;

    /**
     * Error code of NewsMAN when a call is refused for its rate limit
     */
    const RATE_LIMIT_API_ERROR_CODE = 15;

    /**
     * Calls of one batch refused for the rate limit before the export stops
     */
    const RATE_LIMIT_MAX_ATTEMPTS = 3;

    /** @var SaveOrders */
    protected $saveOrdersService;

    /** @var StatusMapper */
    protected $statusMapper;

    public function __construct(Config $config, Logger $logger, SaveOrders $saveOrdersService)
    {
        parent::__construct($config, $logger);
        $this->saveOrdersService = $saveOrdersService;
        $this->statusMapper = new StatusMapper();
    }

    /**
     * @param array $data
     * @return array
     */
    public function process($data = array())
    {
        $this->logger->info('Send orders');

        $data['default_page_size'] = self::DEFAULT_PAGE_SIZE;
        $params = $this->processListParameters($data);
        $filterSql = $this->filtersToSql($params['filters']);

        $extraCondition = '';
        if (!empty($data['last-days'])) {
            $days = (int) $data['last-days'];
            $since = TIME - ($days * 86400);
            $extraCondition = db_quote(" AND o.timestamp >= ?i", $since);
        }

        $orderSql = isset($params['sort'])
            ? ' ORDER BY ' . $params['sort'] . ' ' . $params['order']
            : ' ORDER BY o.order_id DESC';

        $start = (int) $params['start'];
        $end = $start + max(1, (int) $params['limit']);
        $pageSize = $this->getReadPageSize();
        $batchSize = $this->getBatchSize();
        $listId = $this->config->getListId();

        $pending = array();
        $countRead = 0;
        $sent = 0;
        $stopped = false;
        $results = array();
        $offset = $start;

        // The orders are read a page at a time and sent in batches of $batchSize orders per call.
        while ($offset < $end && !$stopped) {
            $limit = min($pageSize, $end - $offset);
            $payloads = $this->getOrderPayloads($extraCondition . $filterSql, $orderSql, $offset, $limit);
            $read = count($payloads);
            $countRead += $read;
            $offset += $limit;
            foreach ($payloads as $payload) {
                $pending[] = $payload;
            }
            unset($payloads);

            $readAll = $read < $limit || $offset >= $end;
            $pendingCount = count($pending);
            while ($pendingCount > 0 && ($pendingCount >= $batchSize || $readAll)) {
                $batch = array_splice($pending, 0, $batchSize);
                $pendingCount = count($pending);
                $outcome = $this->sendBatch($listId, $batch);
                $results[] = $outcome['result'];
                if ('sent' === $outcome['status']) {
                    $sent += count($batch);
                } elseif ('stopped' === $outcome['status']) {
                    $stopped = true;
                    break;
                }
            }

            if ($readAll) {
                break;
            }
        }

        if (0 === $countRead) {
            return array('status' => 'No orders found.');
        }

        $status = sprintf('Sent to NewsMAN %d orders out of total %d.', $sent, $countRead);
        if ($stopped) {
            $status .= ' The rate limit of NewsMAN was reached: the export stopped, call it again later to send the remaining orders.';
        }

        return array(
            'status'  => $status,
            'results' => $results,
        );
    }

    /**
     * Read one page of orders and build their remarketing.saveOrders payloads
     *
     * @param string $conditionSql Extra WHERE conditions.
     * @param string $orderSql     ORDER BY clause.
     * @param int    $start
     * @param int    $limit
     * @return array
     */
    protected function getOrderPayloads($conditionSql, $orderSql, $start, $limit)
    {
        $orders = db_get_array(
            "SELECT o.order_id, o.email, o.firstname, o.lastname, o.phone, o.b_phone,"
            . " o.total, o.discount, o.shipping_cost, o.status, o.timestamp"
            . " FROM ?:orders AS o"
            . " WHERE o.is_parent_order != 'Y'" . $conditionSql
            . $orderSql
            . " LIMIT ?i, ?i",
            $start,
            $limit
        );

        if (empty($orders)) {
            return array();
        }

        // Batch-fetch products
        $orderIds = array();
        foreach ($orders as $order) {
            $orderIds[] = $order['order_id'];
        }

        $langCode = CART_LANGUAGE;
        $allProducts = db_get_array(
            "SELECT od.order_id, od.product_id, od.amount, od.price"
            . " FROM ?:order_details AS od"
            . " WHERE od.order_id IN (?n)",
            $orderIds
        );

        $productsByOrder = array();
        foreach ($allProducts as $item) {
            $productsByOrder[$item['order_id']][] = array(
                'id'             => (string) $item['product_id'],
                'quantity'       => (int) $item['amount'],
                'price'          => number_format((float) $item['price'], 2, '.', ''),
                // Newsman rejects the whole order ("No valid purchases sent") without it.
                'variation_code' => '',
            );
        }

        // Batch-fetch coupon codes
        $couponRows = db_get_array(
            "SELECT order_id, data FROM ?:order_data WHERE type = 'C' AND order_id IN (?n)",
            $orderIds
        );
        $couponsByOrder = array();
        foreach ($couponRows as $row) {
            if (!empty($row['data'])) {
                if (isset($couponsByOrder[$row['order_id']])) {
                    $couponsByOrder[$row['order_id']] .= ',' . $row['data'];
                } else {
                    $couponsByOrder[$row['order_id']] = $row['data'];
                }
            }
        }

        // Build order payloads
        $orderPayloads = array();
        $currency = defined('CART_PRIMARY_CURRENCY') ? CART_PRIMARY_CURRENCY : '';

        foreach ($orders as $order) {
            $oid = $order['order_id'];
            $phone = !empty($order['b_phone']) ? $order['b_phone'] : $order['phone'];

            $orderPayloads[] = array(
                'order_no'      => (string) $oid,
                'lastname'      => $order['lastname'],
                'firstname'     => $order['firstname'],
                'email'         => $order['email'],
                'phone'         => !empty($phone) ? $this->cleanPhone($phone) : '',
                'status'        => $this->statusMapper->toNewsman($order['status']),
                'created_at'    => date('Y-m-d H:i:s', $order['timestamp']),
                'discount_code' => isset($couponsByOrder[$oid]) ? $couponsByOrder[$oid] : '',
                'discount'      => number_format(abs((float) $order['discount']), 2, '.', ''),
                'shipping'      => number_format((float) $order['shipping_cost'], 2, '.', ''),
                'rebates'       => 0,
                'fees'          => 0,
                'total'         => number_format((float) $order['total'], 2, '.', ''),
                // Newsman rejects the whole order ("No valid purchases sent") without it.
                'currency'      => $currency,
                'products'      => isset($productsByOrder[$oid]) ? $productsByOrder[$oid] : array(),
            );
        }

        return $orderPayloads;
    }

    /**
     * Send one batch of orders to remarketing.saveOrders, within the NewsMAN rate limit.
     * The export waits for the rate limit: it runs in a request from NewsMAN or from a cron, never in a customer's page.
     *
     * @param string $listId
     * @param array  $batch
     * @return array Keys status (sent, failed or stopped: refused for the rate limit too many times) and result.
     */
    protected function sendBatch($listId, $batch)
    {
        $attempt = 0;
        while (true) {
            $wait = $this->getRateLimitWait();
            if ($wait > 0) {
                $this->logger->notice(sprintf('Rate limit of remarketing.saveOrders reached: waiting %d seconds', $wait));
                $this->waitSeconds($wait);
            }
            $this->recordRateLimitCall();

            try {
                return array(
                    'status' => 'sent',
                    'result' => $this->saveOrdersService->execute($listId, $batch),
                );
            } catch (\Exception $e) {
                if (self::RATE_LIMIT_API_ERROR_CODE !== (int) $e->getCode()) {
                    $this->logger->error('SendOrders batch error: ' . $e->getMessage());
                    return array('status' => 'failed', 'result' => array('error' => $e->getMessage()));
                }

                $this->blockRateLimit();
                ++$attempt;
                if ($attempt >= self::RATE_LIMIT_MAX_ATTEMPTS) {
                    $this->logger->error(sprintf('remarketing.saveOrders was refused by the rate limit of NewsMAN too many times: %d orders were not sent', count($batch)));
                    return array('status' => 'stopped', 'result' => array('error' => $e->getMessage()));
                }
            }
        }
    }

    /**
     * Seconds to wait before the next call to remarketing.saveOrders
     *
     * @return int
     */
    public function getRateLimitWait()
    {
        $state = $this->getRateLimitState();
        $now = time();
        if (!empty($state['blocked_until']) && (int) $state['blocked_until'] > $now) {
            return (int) $state['blocked_until'] - $now;
        }

        $calls = $this->getRecentCalls($state);
        if (count($calls) < self::RATE_LIMIT_CALLS) {
            return 0;
        }
        sort($calls);
        $oldest = $calls[count($calls) - self::RATE_LIMIT_CALLS];

        return max(1, $oldest + self::RATE_LIMIT_SECONDS - $now);
    }

    /**
     * Wait, with time added to the PHP time limit
     *
     * @param int $seconds
     * @return void
     */
    protected function waitSeconds($seconds)
    {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit((int) $seconds + 300);
        }
        sleep((int) $seconds);
    }

    /**
     * @return void
     */
    protected function recordRateLimitCall()
    {
        $state = $this->getRateLimitState();
        $state['calls'] = $this->getRecentCalls($state);
        $state['calls'][] = time();
        $this->saveRateLimitState($state);
    }

    /**
     * After a refusal for the rate limit, no call is made for a whole window
     *
     * @return void
     */
    protected function blockRateLimit()
    {
        $state = $this->getRateLimitState();
        $state['blocked_until'] = time() + self::RATE_LIMIT_SECONDS;
        $this->saveRateLimitState($state);
    }

    /**
     * Calls of the current window
     *
     * @param array $state
     * @return array
     */
    protected function getRecentCalls($state)
    {
        $since = time() - self::RATE_LIMIT_SECONDS;
        $calls = array();
        if (!empty($state['calls']) && is_array($state['calls'])) {
            foreach ($state['calls'] as $call) {
                if ((int) $call > $since) {
                    $calls[] = (int) $call;
                }
            }
        }
        return $calls;
    }

    /**
     * Rate limit state of the NewsMAN account, shared by the exports of all storefronts of that account.
     * Read from the database each time (not from the request cache), so concurrent exports see each other's calls.
     *
     * @return array
     */
    protected function getRateLimitState()
    {
        $data = db_get_field('SELECT data FROM ?:storage_data WHERE data_key = ?s', $this->getRateLimitKey());
        $state = !empty($data) ? json_decode($data, true) : array();
        return is_array($state) ? $state : array();
    }

    /**
     * @param array $state
     * @return void
     */
    protected function saveRateLimitState($state)
    {
        fn_set_storage_data($this->getRateLimitKey(), json_encode($state));
    }

    /**
     * Storage key of the rate limit of the NewsMAN account
     *
     * @return string
     */
    protected function getRateLimitKey()
    {
        return 'newsman_save_orders_calls_' . substr(md5((string) $this->config->getUserId()), 0, 12);
    }

    /**
     * Orders sent to NewsMAN in one remarketing.saveOrders call
     *
     * @return int
     */
    public function getBatchSize()
    {
        return self::BATCH_SIZE;
    }

    /**
     * Orders read from the database at a time
     *
     * @return int
     */
    public function getReadPageSize()
    {
        return self::READ_PAGE_SIZE;
    }

    /**
     * @return array
     */
    public function getWhereParametersMapping()
    {
        return array(
            'created_at'  => array('field' => 'o.timestamp', 'quote' => false, 'type' => 'int'),
            // ?:orders has no updated_timestamp column (that is the products
            // table); updated_at stays 0 until the order is first updated.
            'modified_at' => array('field' => 'IF(o.updated_at > 0, o.updated_at, o.timestamp)', 'quote' => false, 'type' => 'int'),
            'order_id'    => array('field' => 'o.order_id', 'quote' => false, 'type' => 'int'),
            'order_ids'   => array('field' => 'o.order_id', 'quote' => false, 'type' => 'int', 'multiple' => true),
        );
    }

    /**
     * @return array
     */
    public function getAllowedSortFields()
    {
        return array(
            'created_at'  => 'o.timestamp',
            'order_id'    => 'o.order_id',
        );
    }
}
