<?php namespace App\Http\Controllers\App\Market;

use App\Http\Base\App as BaseController;
use App\Libraries\Filters;
use App\Models\User\Network;
use App\Models\User\NetworkInfos;
use App\Models\User\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

class Exchange extends BaseController
{
    protected $topmenu;

    public function __construct()
    {
        parent::__construct();
        if( !$this->user->hasRight('token_market_exchange')) {
            return abort(403);
        }
    }

    public function index(Request $request)
    {
        $this->cancelOrder();
        $dataOpenOrders = \App\Models\Market\Exchange::where('wl_id', $this->whiteLabel->id)
            ->whereNotNull('parent_id')
            ->where(function ($q) {
                $q->where('buyer_id', $this->user->id)
                    ->orWhere('seller_id', $this->user->id);
            })
            ->where(function ($q) {
                $q->whereIn('buyer_status', ['open', 'pending'])
                ->orWhereIn('seller_status', ['open', 'pending']);
        });

        $dataOpenOrders->orderBy('created_at', 'DESC');
        $myOpenOrders = $dataOpenOrders->get();

        $dataHistory = \App\Models\Market\Exchange::query();
        $dataHistory->where('wl_id', $this->whiteLabel->id);
        $dataHistory->whereNotNull('parent_id');
        $dataHistory->where(function ($q) {
            $q->where('buyer_id', $this->user->id)
                ->orWhere('seller_id', $this->user->id);
        });

        $dataHistory->whereIn('buyer_status', ['paid', 'canceled', 'support']);
        $dataHistory->whereIn('seller_status', ['confirm', 'canceled', 'support']);

        $filters = new Filters($request);

        if ($filters->has('payment_method')) {
            $dataHistory->where('payment_method', $filters->get('payment_method'));
        }

        if ($filters->has('status')) {
            $dataHistory->where('buyer_status', $filters->get('status'))
                ->orWhere('seller_status', $filters->get('status'));
        }

        $selectedDate = NULL;
        if ($filters->has('date-range')) {
            list($fromDate, $toDate) = explode(' - ', $filters->get('date-range'));

            $selectedDate = $filters->get('date-range');

            $dataHistory->where(function ($query) use ($fromDate, $toDate) {
                $query->whereRaw("DATE_FORMAT(`created_at`,'%Y-%m-%d') >= ?", [(new \DateTime($fromDate))->format('Y-m-d')]);
                $query->whereRaw("DATE_FORMAT(`created_at`,'%Y-%m-%d') <= ?", [(new \DateTime($toDate))->format('Y-m-d')]);
            });
        } else {
            $dataHistory->where(function ($query) {
                $query->whereRaw("DATE_FORMAT(`created_at`,'%Y-%m-%d') >= ?", [(new \DateTime('first day of this month'))->format('Y-m-d')]);
                $query->whereRaw("DATE_FORMAT(`created_at`,'%Y-%m-%d') <= ?", [(new \DateTime('now'))->format('Y-m-d')]);
            });
        }

        $dataHistory->orderBy('created_at', 'DESC');

        if($request->filled('perPage')){
            Session::put('market_exchange_orders_perPage', $request->get('perPage'));
            return redirect(route('app.market.exchange'));
        }
        $sessionPerPage = Session::get('market_exchange_orders_perPage');
        $perPage = ($sessionPerPage ? $sessionPerPage : 20);

        $dataPaginate = $dataHistory->paginate($perPage);
        $dataPaginate->appends($filters->all());

        $date = new \DateTime('now');

        return view('contents.' . $this->configs['app_root'] . '.market.exchange_page', [
            'activeTopMenu' => 'market_exchange',
            'activeSubMenu' => 'my_open_orders',
            'filters' => $filters,
            'selectedDate' => $selectedDate,
            'results' => $dataPaginate,
            'my_open_orders' => $myOpenOrders,
            'user_id' => $this->user->id,
            'perPage' => $perPage,
            'method' => \App\Models\Market\Exchange::getPaymentMethodSelectBox(),
            'status' => \App\Models\Market\Exchange::getStatusSelectBox(),
            'dateNow' => $date->format('m/d/Y'),
            'firstDayMonth' => $date->modify('first day of this month')->format('m/d/Y'),
        ]);
    }

    public function buySellView(Request $request)
    {
        $path = explode('/', $request->path());
        $type = $path[count($path) - 1];

        $data = \App\Models\Market\Exchange::with('children')
            ->where('wl_id', $this->whiteLabel->id)
            ->whereNull('parent_id')
            ->where('amount', '>', 0);

        if ($type == 'buy') {
            $orderBy = 'DESC';
            $data->whereNotNull('buyer_id');
            $data->where(function ($q) {
                $q->whereNotNull('buyer_status')
                    ->whereNotIn('buyer_status', ['canceled']);
            });

        } else {
            $orderBy = 'ASC';
            $data->whereNotNull('seller_id');
            $data->where(function ($q) {
                $q->whereNotNull('seller_status')
                    ->whereNotIn('seller_status', ['canceled']);
            });
        }

        $data->orderBy('price', $orderBy);

        $this->updateStatusForAllRequest();

        if($request->filled('perPage')){
            Session::put('market_exchange_' . $type . '_perPage', $request->get('perPage'));
            return redirect(route('app.market.exchange.' . $type));
        }
        $sessionPerPage = Session::get('market_exchange_' . $type . '_perPage');
        $perPage = ($sessionPerPage ? $sessionPerPage : 20);
        $dataPaginate = $data->paginate($perPage);

        return view('contents.' . $this->configs['app_root'] . '.market.buy_sell_page', [
            'activeTopMenu' => 'market_exchange',
            'activeSubMenu' => $type,
            'type' => strtoupper($type),
            'results' => $dataPaginate,
            'cancelRequest' => $this->checkCancelRequest($data->get()),
            'user_id' => $this->user->id,
            'perPage' => $perPage,
        ]);
    }


    public function chooseBuySellRequest(Request $request)
    {
        if ($this->user->wl_id != whitelabel()->id) {
            abort(404);
        }

        $data = $request->all();
        $data['payment_method'] = \App\Models\Market\Exchange::getPaymentMethodSelectBox();
        $networkInfos = $this->networkInfos();
        if (!$networkInfos) {
            $networkInfos = NetworkInfos::create([
                'wl_id' => $this->user->wl_id,
                'user_id' => $this->user->id,
            ]);
        }

        if ($networkInfos) {
            $data['available_amount'] = round($networkInfos->current_token_account, 2);
        }

        $content = view(
            'contents.' . $this->configs['app_root'] . '.market.add_buy_sell',
            [
                'title' => html_entity_decode(trans('market.exchange.add.title')),
                'data' => $data
            ])->__toString();


        $this->response->setResponse([
            'title' => html_entity_decode(trans('market.exchange.' . $request->get('type'))),
            'content' => $content,
        ]);
        $this->response->setSuccess(TRUE);
        return $this->response->toJson();
    }

    public function postRequest(Request $request)
    {
        $filters = new Filters($request);

        $validator = \Validator::make($filters->all(), [
            'price' => 'required|numeric|min:0.00000001',
            'quantity' => 'required|numeric|min:1',
            'payment_method' => 'required',
            'wallet_address' => 'required_if:type,==,sell',
        ]);
        $errors = $validator->messages();

        $networkInfos = $this->networkInfos();

        $checkVal = (float)$filters->get('quantity') * 0.01;
        if ($networkInfos && ($filters->get('type') == 'sell' && (float)$networkInfos->current_token_account < $checkVal)) {
            $errors->add('quantity', html_entity_decode(trans('Not enough credit in users account to ' . $filters->get('type') . '!')));
            $errors->add('quantity', html_entity_decode(trans('Max quantity is ' . round($networkInfos->current_token_account, 2))));
        }

        if (count($errors->all()) === 0) {
            $data = [
                'wl_id' => $this->whiteLabel->id,
                'amount' => $filters->get('quantity'),
                'request_amount' => $filters->get('quantity'),
                'price' => (float)$filters->get('price'),
                'currency' => $this->whiteLabel->getSettings('token_name'),
                'payment_method' => $filters->get('payment_method'),
            ];

            if ($filters->get('type') == 'buy') {
                $data['buyer_id'] = $this->user->id;
                $data['buyer_status'] = 'open';
                $order = \App\Models\Market\Exchange::create($data);

            } else {
                $data['seller_id'] = $this->user->id;
                $data['seller_status'] = 'open';
                $data['wallet_address'] = $filters->get('wallet_address');
                $data['commission'] = $filters->get('quantity') * 0.01;

                $order = \App\Models\Market\Exchange::create($data);

                $value = $data['amount'] + $data['commission'];
                $type = 'market_sell';
                $details = sprintf(
                    'Market Exchange %s',
                    $this->user->fullName()
                );
                $networkInfos->addValueToField((-1 *$value), 'current_token_account', $order->id, 'paid', $type, $details, NULL, NULL);
            }

            $this->response->setSuccess(TRUE);
            $this->response->setMessage([
                'type' => 'success',
                'text' => html_entity_decode(trans($filters->get('type') . ' request was successfully')),
                'delay' => 1500,
                'redirect_to' => $request->server('HTTP_REFERER')
            ]);
        }
        $this->response->setErrors($errors);
        return $this->response->toJson();
    }

    public function requestBuySellModal(Request $request)
    {
        $data = \App\Models\Market\Exchange::whereRaw("SHA1(id)=?",[$request->get('id')])
            ->where('wl_id', whitelabel()->id)
            ->get()
            ->first();

        if (!$data) {
            abort(404);
        }

        if (!empty($request->get('type_request'))) {
            $data->setAttribute('type_request', $request->get('type_request'));
        }

        $networkInfos = $this->networkInfos();
        if (!$networkInfos) {
            $networkInfos = NetworkInfos::create([
                'wl_id' => $this->user->wl_id,
                'user_id' => $this->user->id,
            ]);
        }

        if ($networkInfos) {
            $data->setAttribute('available_amount', number_format($networkInfos->current_token_account, 2, '.', ''));
        }

        $content = view(
            'contents.' . $this->configs['app_root'] . '.market.request_buy_sell',
            [
                'title' => html_entity_decode(trans('market.exchange.request_title')),
                'data' => $data
            ])->__toString();


        $this->response->setResponse([
            'title' => html_entity_decode(trans('market.exchange.' . $request->get('type'))),
            'content' => $content,
        ]);
        $this->response->setSuccess(TRUE);
        return $this->response->toJson();
    }

    public function postBuySellModal(Request $request)
    {
        $filters = new Filters($request);

        $validator = \Validator::make($filters->all(), [
            'amount' => 'required|numeric|min:1',
            'wallet_address' => 'required_if:type_request,==,sell',
        ]);
        $errors = $validator->messages();

        if ($filters->get('id')) {
            $exchange = \App\Models\Market\Exchange::whereRaw("SHA1(id)=?",[$filters->get('id')])
                ->where('wl_id', $this->whiteLabel->id);

            if ($filters->get('type_request')) {
                if ($filters->get('type_request') == 'buy') {
                    $exchange->whereNotNull('seller_status');
                } else {
                    $exchange->whereNotNull('buyer_status');
                }
            }

            $exchange = $exchange->get()->first();

            if (!$exchange) {
                abort(404);
            }

            $networkInfos = $this->networkInfos();

            if ($filters->get('amount')) {
                if ($filters->get('amount') > $exchange->amount) {
                    $errors->add('amount', html_entity_decode(trans('Amount is too high')));
                }

                $valueSell = (float)$filters->get('amount') + ((float)$filters->get('amount') * 0.01);
                if ($filters->get('type_request') == 'sell' && (float)$networkInfos->current_token_account < $valueSell) {
                    $errors->add('amount', html_entity_decode(trans('Not enough credit in users account to ' . $filters->get('type_request'))));
                }
            }

            if (count($errors->all()) === 0) {
                if ($filters->get('type_request')) {
                    $clone = $exchange->replicate();
                    $clone->parent_id = $exchange->id;

                    if ($filters->get('type_request') == 'sell') {
                        $clone->seller_id = $this->user->id;
                        $clone->wallet_address = $filters->get('wallet_address');
                        $clone->commission = $filters->get('amount') * 0.01;
                        $clone->amount = $filters->get('amount');
                        $clone->seller_status = 'pending';
                        $clone->buyer_status = 'pending';
                        $clone->request_amount = NULL;

                        $value = $clone->amount + $clone->commission;
                        $type = 'market_sell';
                        $details = sprintf(
                            'Market Exchange Sell -> Buyer Id: %s with amount :%s',
                            $exchange->buyer_id,
                            $value
                        );
                        $networkInfos->addValueToField((-1 *$value), 'current_token_account', $clone->id, 'paid', $type, $details, NULL, NULL);
                    } else {
                        $clone->buyer_id = $this->user->id;
                        $clone->buyer_status = 'pending';
                        $clone->seller_status = 'pending';
                        $clone->wallet_address = NULL;
                        $clone->commission = $filters->get('amount') * 0.01;
                        $clone->amount = $filters->get('amount');
                        $clone->request_amount = NULL;
                    }

                    $exchange->amount = (float)$exchange->amount - $filters->get('amount');

                    $clone->save();
                    $exchange->save();

                    $this->response->setSuccess(TRUE);
                    $this->response->setMessage([
                        'type' => 'success',
                        'text' => html_entity_decode(trans($filters->get('type_request') . ' request was successfully')),
                        'delay' => 1500,
                        'redirect_to' => route('app.market.exchange')
                    ]);
                }
            }
        }

        $this->response->setErrors($errors);
        return $this->response->toJson();
    }

    public function detailOrders(Request $request)
    {
        $data = \App\Models\Market\Exchange::with('parent')
            ->whereRaw("SHA1(id)=?",[$request->get('id')])
            ->where('wl_id', $this->whiteLabel->id)
            ->where(function ($q) {
                $q->where('buyer_id', $this->user->id)
                    ->orWhere('seller_id', $this->user->id);
            })
            ->get()
            ->first();

        if (!$data) {
            abort(404);
        }

        if (empty($data->wallet_address)) {
            $data->wallet_address = $data->parent->wallet_address;
        }

        $data->setAttribute('payment_amount', $this->getPaymentAmount($data));

        //create qr code
        $paymentAddress = $data->wallet_address;
        $generatePaymentLink = $paymentAddress;
        if (strtoupper($data->payment_method) == 'BTC') {
            $generatePaymentLink = 'bitcoin:'.$paymentAddress.'?amount='.$data->payment_amount;
        }

        $data->setAttribute('qrcode', 'data:image/png;base64, ' . base64_encode(\QrCode::format('png')->size(500)->generate($generatePaymentLink)));

        $bidder = 'seller';
        if (is_null($data->parent->buyer_status)) {
            $bidder = 'buyer';
        }

        $data->setAttribute('bidder', $bidder);
        $data->setAttribute('timezone', app()->config['app']['timezone']);
        $data->setAttribute('user_id', $this->user->id);


        $content = view(
            'contents.' . $this->configs['app_root'] . '.market.details',
            [
                'title' => html_entity_decode(trans('market.exchange.add.details.title')),
                'data' => $data,
            ])->__toString();


        $this->response->setResponse([
            'title' => html_entity_decode(trans('market.exchange.details')),
            'content' => $content,
            'exchange' => $data
        ]);

        $this->response->setSuccess(TRUE);
        return $this->response->toJson();
    }

    public function postDetails(Request $request)
    {
        $filters = new Filters($request);
        if ($filters->get('btn_action')) {
            $exchange = \App\Models\Market\Exchange::with(['parent', 'buyer', 'seller'])
                ->whereRaw("SHA1(id)=?",[$filters->get('id')])
                ->where('wl_id', $this->whiteLabel->id)
                ->where(function ($q) {
                    $q->where('buyer_id', $this->user->id)
                        ->orWhere('seller_id', $this->user->id);
                })
                ->get()
                ->first();

            if (!$exchange) {
                abort(404);
            }

            switch ($filters->get('btn_action')) {
                case 'paid':
                    // check if the buyer has made  payment
                    $exchange->buyer_status = 'paid';

                    $this->sendMail($exchange, 'buyer', 'paid');
                    $this->sendMail($exchange, 'seller', 'paid');

                    $report = [
                        'type' => 'success',
                        'message' => 'Paid was successfully'
                    ];
                    break;
                case 'cancel':
                    $exchange->buyer_status = 'canceled';
                    $exchange->seller_status = 'canceled';
                    $exchange->parent->amount = (float)$exchange->parent->amount + (float)$exchange->amount;

                    if ($exchange->buyer_id == $this->user->id) {
                        $this->sendMail($exchange, 'seller', 'cancel');
                        $this->sendMail($exchange, 'buyer', 'request_cancel');
                    } elseif ($exchange->seller_id == $this->user->id) {
                        $networkInfos = $this->networkInfos();
                        $value = $exchange->amount + $exchange->commission;
                        $type = 'market_sell';
                        $details = sprintf(
                            'Market Exchange Cancel Transaction with amount: %s from : %s',
                            $value,
                            $this->user->fullName()
                        );
                        $networkInfos->addValueToField((1 *$value), 'current_token_account', $exchange->id, 'paid', $type, $details, NULL, NULL);

                        $this->sendMail($exchange, 'buyer', 'cancel');
                        $this->sendMail($exchange, 'seller', 'request_cancel');
                    }

                    $report = [
                        'type' => 'success',
                        'message' => 'Cancel request was successfully'
                    ];
                    break;
                case 'confirm':
                    $exchange->seller_status = 'confirm';

                    $networkInfos = $this->networkInfos($exchange->buyer_id);

                    $type = 'market_buy';
                    $details = sprintf(
                        'Market Exchange Confirm -> Seller Id: %s to Buyer Id: %s with amount: %s',
                        $exchange->seller_id,
                        $exchange->buyer_id,
                        $exchange->amount
                    );
                    $networkInfos->addValueToField((1 *$exchange->amount), 'current_token_account', $exchange->id, 'paid', $type, $details, NULL, NULL);

                    $this->sendMail($exchange, 'buyer', 'confirm');
                    $this->sendMail($exchange, 'seller', 'confirm');

                    $report = [
                        'type' => 'success',
                        'message' => 'Confirm request was successfully'
                    ];
                    break;
                case 'support':
                    // please support for payment
                    $validator = \Validator::make($filters->all(), [
                        'description_support' => 'required',
                    ]);
                    $errors = $validator->messages();
                    if (count($errors->all()) === 0) {
                        $details = [];
                        if ($filters->get('description_support')) {
                            if ($exchange->buyer_id == $this->user->id) {
                                $exchange->buyer_status = 'support';
                                $details['buyer'] = [
                                    'type' => 'request',
                                    'message' => $filters->get('description_support')
                                ];
                            } elseif ($exchange->seller_id == $this->user->id) {
                                $exchange->seller_status = 'support';
                                $details['seller'] = [
                                    'type' => 'request',
                                    'message' => $filters->get('description_support')
                                ];
                            }

                            if (json_decode($exchange->details, true) !== NULL) {
                                $detailsExist = json_decode($exchange->details, true);
                                $exchange->details = json_encode(array_merge($detailsExist, $details));
                            } else {
                                $exchange->details = json_encode($details);
                            }

                            $report = [
                                'type' => 'success',
                                'message' => 'Support request was successfully'
                            ];
                        }
                    } else {
                        $this->response->setErrors($errors);

                    }
                    break;
            }

            $exchange->push();
        }


        if (!empty($report)) {
            $this->response->setSuccess(TRUE);
            $this->response->setMessage([
                'type' => $report['type'],
                'text' => html_entity_decode(trans($report['message'])),
                'delay' => 500,
                'redirect_to' => $request->server('HTTP_REFERER')
            ]);
        }

        return $this->response->toJson();
    }

    private function getPaymentAmount($data)
    {
        if ($data->payment_method == 'btc') {
            $pair = 'BTCUSD';
            $source = 'bitaps';
            $decimal = 8;
        } else {
            $pair = 'USTUSD';
            $source = 'bitfinex';
            $decimal = 6;
        }

        $cryptoPrice = getCryptoPrice($pair, $source);

        if (is_float($cryptoPrice)) {
            \App\Models\Market\Exchange::where('id', $data->id)
                ->where('wl_id', $data->wl_id)
                ->update(
                    [
                        'exchange_price' => $cryptoPrice,
                        'crypto_amount' => round(($data->amount * $data->price) / $cryptoPrice, $decimal),
                    ]
                );

            return round(($data->amount * $data->price) / $cryptoPrice, $decimal);
        }
    }

    public function editModal(Request $request)
    {
        $data = \App\Models\Market\Exchange::whereRaw("SHA1(id)=?",[$request->get('id')])
            ->where('wl_id', whitelabel()->id)
            ->get()
            ->first();

        if (!$data) {
            abort(404);
        }

        $content = view(
            'contents.' . $this->configs['app_root'] . '.market.edit_modal',
            [
                'title' => html_entity_decode(trans('market.exchange.edit.title')),
                'data' => $data
            ])->__toString();


        $this->response->setResponse([
            'title' => html_entity_decode(trans('market.exchange.edit_response_title')),
            'content' => $content,
        ]);
        $this->response->setSuccess(TRUE);
        return $this->response->toJson();
    }

    public function update(Request $request)
    {
        $filters = new Filters($request);

        $validator = \Validator::make($filters->all(), [
            'price' => 'required|numeric|min:0.00000001',
        ]);
        $errors = $validator->messages();
        if (count($errors->all()) === 0) {
            $exchange = \App\Models\Market\Exchange::whereRaw("SHA1(id)=?",[$filters->get('id')])
                ->where('wl_id', $this->whiteLabel->id)
                ->where(function ($q) {
                    $q->where('buyer_id', $this->user->id);
                    $q->orWhere('seller_id', $this->user->id);
                })
                ->update(['price' => $filters->get('price')]);

            if (!$exchange) {
                abort(404);
            }

            $path = explode('/', $request->server('HTTP_REFERER'));
            $type = $path[count($path) - 1];

            $this->response->setSuccess(TRUE);
            $this->response->setMessage([
                'type' => 'success',
                'text' => html_entity_decode(trans('Update price was successfully')),
                'delay' => 500,
                'redirect_to' => route('app.market.exchange.' . $type)
            ]);
        }

        $this->response->setErrors($errors);
        return $this->response->toJson();
    }

    public function cancelRequest(Request $request)
    {
        if ($request->get('id')) {
            $exchange = \App\Models\Market\Exchange::whereRaw("SHA1(id)=?",[$request->get('id')])
                ->where('wl_id', $this->whiteLabel->id)
                ->where(function ($q) {
                    $q->where('buyer_id', $this->user->id);
                    $q->orWhere('seller_id', $this->user->id);
                })
                ->get()
                ->first();

            if (!$exchange) {
                abort(404);
            }

            $path = explode('/', $request->server('HTTP_REFERER'));
            $type = $path[count($path) - 1];

            $updateField = 'buyer_status';
            if ($type == 'sell') {
                $updateField = 'seller_status';

                $networkInfos = $this->networkInfos();
                $value = $exchange->amount;
                $type = 'market_sell';
                $details = sprintf(
                    'Market Exchange Cancel with amount: %s from : %s',
                    $value,
                    $this->user->fullName()
                );
                $networkInfos->addValueToField((1 *$value), 'current_token_account', $exchange->id, 'paid', $type, $details, NULL, NULL);
            }

            $exchange->{$updateField} = 'canceled';
            $exchange->details = json_encode(['type' => 'cancel_request']);

            $exchange->save();

            $this->response->setSuccess(TRUE);
            $this->response->setMessage([
                'type' => 'success',
                'text' => trans('market.exchange.cancel_request_success'),
                'redirect_to' => $request->server('HTTP_REFERER'),
                'delay' => 1500
            ]);
        } else {
            $this->response->setSuccess(FALSE);
            $this->response->setMessage([
                'type' => 'success',
                'text' => trans('market.exchange.cancel_request_error'),
                'redirect_to' => $request->server('HTTP_REFERER'),
                'delay' => 1500
            ]);
        }

        return $this->response->toJson();
    }

    private function sendMail($exchange, $type, $action)
    {
        if (empty($exchange->wallet_address)) {
            $exchange->wallet_address = $exchange->parent->wallet_address;
        }

        if (empty($exchange->crypto_amount)) {
            $amount = $this->getPaymentAmount($exchange);
        } else {
            $amount = $exchange->crypto_amount;
        }

        $mail = (new \App\Libraries\Mailer())
            ->setLanguage($exchange->{$type}->language)
            ->setConfig(
                [
                    'to' => $exchange->{$type}->email,
                    'subject' => html_entity_decode(trans(
                        "emails.subject.market.exchange_{$type}_{$action}",
                        [],
                        $exchange->{$type}->language->iso2
                    )),
                ]
            )
            ->setUserInfos(['business_id' => $exchange->{$type}->contact->business_id ?? null, 'user_id' => $exchange->{$type}->id ?? null, 'contact_id' => $exchange->{$type}->contact->id ?? null, 'module' => 'market_exchange', 'item_id' => $exchange->id])
            ->setTemplate(
                "market.exchange_{$type}_{$action}",
                [
                    'buyer_name' => $exchange->buyer->fullName(),
                    'seller_name' => $exchange->seller->fullName(),
                    'amount' => $amount ?? '',
                    'wallet_address' => $exchange->wallet_address,
                ]
            )
            ->addHeader('path','Return-Path', 'bounce@'. whitelabel()->domain)
            ->addHeader('text','IsTransactional', 'True');
        $mail = $mail->send();

        if ($mail['success']) {
            $notification = $exchange->{$type}->getNotification('system_emails');
            $data = [
                'title' => html_entity_decode(trans("emails.subject.market.exchange_{$type}_{$action}", [], $exchange->{$type}->language->iso2)),
                'content' => trans('notification_templates.system_emails', [], $exchange->{$type}->language->iso2),
                'link' => routeForWhiteLabel($exchange->{$type}->wl->domain, route('site.open.email.in.browser', ['emailHistory' => sha1($mail['email_history'])])),
                'type' => 'extern'
            ];
            $data = $exchange->{$type}->wl->createNotifications('system_emails', $notification, $data);
            $exchange->{$type}->sendNotification($data);
        }
    }

    private function checkCancelRequest($exchange)
    {
        $check = [];
        foreach ($exchange as $item) {
            if ($item->children->count() > 0) {
                $children = true;
                $buyerStatus = array_unique(array_column($item->children->toArray(), 'buyer_status'));
                $sellerStatus = array_unique(array_column($item->children->toArray(), 'seller_status'));
            } else {
                $children = false;
                $buyerStatus = [];
                $sellerStatus = [];
            }

            if ($children == false || in_array($buyerStatus[0], ['paid', 'canceled']) || in_array($sellerStatus[0], ['paid', 'canceled'])) {
                $check[$item->id] = true;
            }
        }

        return $check;
    }

    private function cancelOrder()
    {
        $data = \App\Models\Market\Exchange::with('children')
            ->where('wl_id', $this->whiteLabel->id)
            ->whereNull('parent_id')
            ->get();

        if (!$data) {
            abort(403);
        }

        foreach ($data as $item) {
           foreach ($item->children as $child) {
               if ($child->buyer_status == 'pending' && $child->seller_status == 'pending') {
                   $createdAt = new \DateTime($child->created_at);
                   $currentDate = new \DateTime();
                   $diff = $currentDate->diff($createdAt);
                   if (($diff->d == 0 && $diff->h >= 4) || $diff->d >= 1) {
                       $child->buyer_status = 'canceled';
                       $child->seller_status = 'canceled';
                       $item->amount = $item->amount + $child->amount;

                       $networkInfos = $this->networkInfos($child->seller_id);
                       $value = $child->amount;
                       $type = 'market_sell';
                       $details = 'Market Exchange Automatic Cancel Order';
                       $networkInfos->addValueToField((1 *$value), 'current_token_account', $child->id, 'paid', $type, $details, NULL, NULL);
                   }
               }
           }
            $item->push();
        }
    }


    private function updateStatusForAllRequest()
    {
        $exchanges = \App\Models\Market\Exchange::with('children')
            ->where('wl_id', $this->whiteLabel->id)
            ->whereNull('parent_id')
            ->get();

        if (!$exchanges) {
            abort(403);
        }

        foreach ($exchanges as $exchange) {
            $buyerStatus = array_column($exchange->children->toArray(), 'buyer_status');
            $sellerStatus = array_column($exchange->children->toArray(), 'seller_status');

            if (($exchange->buyer_status == 'open' || $exchange->seller_status == 'open') && count(array_unique($buyerStatus)) == 1 && count(array_unique($sellerStatus)) == 1) {
                if ($buyerStatus[0] == 'paid' &&  $sellerStatus[0] == 'confirm') {
                    if ($exchange->buyer_status != NULL) {
                        $exchange->buyer_status = 'paid';
                    }

                    if ($exchange->seller_status != NULL) {
                        $exchange->seller_status = 'confirm';
                    }
                    $exchange->push();
                }
            }
        }
    }

    private function networkInfos($requestType = null)
    {
        return NetworkInfos::where('wl_id', whitelabel()->id)
            ->where('user_id', $requestType !== null ? $requestType : $this->user->id)
            ->get()
            ->first();
    }
}
