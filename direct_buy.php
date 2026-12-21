<?php

if (!isset($user) || empty($user['id'])) {
    $user = select("user", "*", "id", $from_id, "select");
    
    if (!$user) {
        $date = time();
        $randomString = bin2hex(random_bytes(6));
        $valueverify = ($setting['verifystart'] != "onverify") ? 1 : 0;
        
        $stmt = $pdo->prepare("INSERT IGNORE INTO user (id, step, limit_usertest, User_Status, number, Balance, pagenumber, username, agent, message_count, last_message_time, affiliates, affiliatescount, cardpayment, number_username, namecustom, register, verify, codeInvitation, pricediscount, maxbuyagent, joinchannel, score, status_cron) VALUES (:from_id, 'none', :limit_usertest_all, 'Active', 'none', '0', '1', :username, 'f', '0', '0', '0', '0', :showcard, '100', 'none', :date, :verifycode, :codeInvitation, '0', '0', '0', '0', '1')");
        
        $stmt->execute([
            ':from_id' => $from_id,
            ':limit_usertest_all' => $setting['limit_usertest_all'],
            ':username' => $username,
            ':showcard' => $setting['showcard'],
            ':date' => $date,
            ':verifycode' => $valueverify,
            ':codeInvitation' => $randomString
        ]);

        $user = select("user", "*", "id", $from_id, "select");
    }
}

global $ManagePanel;
if (!isset($ManagePanel) || !($ManagePanel instanceof ManagePanel)) {
    if (class_exists('ManagePanel')) {
        $ManagePanel = new ManagePanel();
    }
}
if (empty($user['agent'])) { $user['agent'] = 'f'; }
if (!isset($admin_ids) || !is_array($admin_ids)) {
    $admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
    if (!is_array($admin_ids)) $admin_ids = [];
}

if (!isset($reporttest)) {
    $reporttest = config_get('topic', 'reporttest') ?? 0;
}

if (isset($text) && (strpos($text, "/start usertest") === 0 || strpos($text, "/start test") === 0)) {
    
    if (!check_active_btn($setting['keyboardmain'], "text_usertest")) {
        sendmessage($from_id, $textbotlang['users']['usertest']['unavailable'], null, 'HTML');
        return;
    }

    if ($user['limit_usertest'] <= 0 && !in_array($from_id, $admin_ids)) {
        $keyboard_buy_direct = json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['keyboard']['buySubscription'], 'callback_data' => 'buy']]
            ]
        ]);
        sendmessage($from_id, $textbotlang['users']['usertest']['limitwarning'], $keyboard_buy_direct, 'html');
        return;
    }

    $locationproduct = select("marzban_panel", "*", "TestAccount", "ONTestAccount", "count");

    if ($locationproduct == 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }

    $panel = select("marzban_panel", "*", "TestAccount", "ONTestAccount", "select");
    $marzban_list_get = $panel;

    if ($marzban_list_get['type'] == "Manualsale") {
        $stmt = $pdo->prepare("SELECT * FROM manualsell WHERE codepanel = :codepanel AND codeproduct = 'usertest' AND status = 'active'");
        $stmt->bindParam(':codepanel', $marzban_list_get['code_panel']);
        $stmt->execute();
        if ($stmt->rowCount() == 0) {
            sendmessage($from_id, $textbotlang['users']['sell']['stockFinished'], null, 'HTML');
            return;
        }
    }
    
    $limit_usertest = $user['limit_usertest'] - 1;
    update("user", "limit_usertest", $limit_usertest, "id", $from_id);

    $username_base = (!empty($username) && $username != 'none') ? $username : $from_id;
    $username_ac = generateUsername($from_id, $marzban_list_get['MethodUsername'], $username_base, "", "test", $marzban_list_get['namecustom'], $user['namecustom']);
    $username_ac = strtolower($username_ac);

    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_ac);
    
    if (!isset($usernameinvoice) || !is_array($usernameinvoice)) {
        $usernameinvoice = select("invoice", "username", null, null, "FETCH_COLUMN");
    }

    if (isset($DataUserOut['username']) || in_array($username_ac, $usernameinvoice)) {
        $username_ac = $username_ac . rand(11, 99);
    }

    $datac = array(
        'expire' => strtotime(date("Y-m-d H:i:s", strtotime("+" . $marzban_list_get['time_usertest'] . "hours"))),
        'data_limit' => $marzban_list_get['val_usertest'] * 1048576,
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'usertest'
    );

    $date = time();
    $invoice_rand_id = bin2hex(random_bytes(4));
    $notifctions = json_encode(['volume' => false, 'time' => false]);
    $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $Status = "active";
    $p_name = $textbotlang['common']['labels']['testServiceName'];
    $p_price = "0";
    
    $stmt->execute([$from_id, $invoice_rand_id, $username_ac, $date, $marzban_list_get['name_panel'], $p_name, $p_price, $marzban_list_get['val_usertest'], $marzban_list_get['time_usertest'], $Status, $notifctions]);

    $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], "usertest", $username_ac, $datac);
    if (!is_array($dataoutput) || empty($dataoutput['username'])) {
        $dataoutput['msg'] = json_encode($dataoutput['msg'] ?? $dataoutput ?? 'unknown error');
        sendmessage($from_id, $textbotlang['users']['usertest']['errorcreat'], $keyboard, 'html');
        $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorTestAccountCreate'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $texterros,
                'parse_mode' => "HTML"
            ]);
        }
        step('home', $from_id);
        update("invoice", "Status", "Unsuccessful", "id_invoice", $invoice_rand_id);
        update("user", "limit_usertest", $user['limit_usertest'], "id", $from_id);
        return;
    }

    $output_config_link = "";
    $config = "";
    $output_config_link = ($marzban_list_get['sublink'] == "onsublink" && !empty($dataoutput['subscription_url'])) ? $dataoutput['subscription_url'] : "";
    if ($marzban_list_get['config'] == "onconfig" && !empty($dataoutput['configs']) && is_array($dataoutput['configs'])) {
        foreach ($dataoutput['configs'] as $conf) {
            $conf = trim($conf);
            if ($conf !== '') {
                $config .= "\n" . $conf;
            }
        }
    }

    $usertestinfo = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => "helpbtn"],
            ]
        ]
    ]);

    if ($marzban_list_get['type'] == "WGDashboard") {
        $textbotlang['textbot']['afterText'] = $textbotlang['users']['sell']['created'];
    }
    $textbotlang['textbot']['afterText'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterText'];
    $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterText']);
    $textcreatuser = str_replace('{name_service}', $textbotlang['common']['labels']['test'], $textcreatuser);
    $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
    $textcreatuser = str_replace('{day}', $marzban_list_get['time_usertest'], $textcreatuser);
    $textcreatuser = str_replace('{volume}', $marzban_list_get['val_usertest'], $textcreatuser);
    $textcreatuser = str_replace('{config}', !empty($output_config_link) ? "<code>{$output_config_link}</code>" : "", $textcreatuser);
    $textcreatuser = str_replace('{links}', $config, $textcreatuser);
    $textcreatuser = str_replace('{links2}', $output_config_link, $textcreatuser);
    if ($marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
        $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
        update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $invoice_rand_id);
    }
    $sub_link_test = (!empty($dataoutput['subscription_url']) && filter_var($dataoutput['subscription_url'], FILTER_VALIDATE_URL)) ? $dataoutput['subscription_url'] : $output_config_link;
    sendMessageService($marzban_list_get, $dataoutput['configs'], $sub_link_test, $dataoutput['username'], $usertestinfo, $textcreatuser, $invoice_rand_id, wireguard: $dataoutput['wireguard'] ?? []);
    
$discount_text = "🎉 <b>تبریک! هدیه‌ی ۳۰٪ تخفیف ویژه، برای شما فعال شد.</b>\n\n"
        . "• کد تخفیف: <code>05d795fa</code>\n"
        . "• مهلت استفاده: <b>۲ روز</b>\n\n"
        . "این تخفیف منحصراً برای اکانت شما در نظر گرفته شده است.\n"
        . "جهت تهیه اشتراک، از گزینه‌های زیر اقدام نمایید ⚡️";

    $discount_keyboard = json_encode([
        'inline_keyboard' => [
            [              
            ['text' => 'کپی کد تخفیف', 'copy_text' => ['text' => '05d795fa']],

            ],
            [
            ['text' => '🛍 خرید اشتراک', 'callback_data' => 'buy', 'style' => 'primary'],
            ]
        ]
    ]);

    sendmessage($from_id, $discount_text, $discount_keyboard, 'HTML');
    step('home', $from_id);
    
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
        $value = intval($user['number_username']) + 1;
        update("user", "number_username", $value, "id", $from_id);
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($setting['numbercount']) + 1;
            config_set('setting', "numbercount", $value);
        }
    }
    
    if (strlen($setting['Channel_Report']) > 0) {
        $timejalali = jdate('Y/m/d H:i:s');
        $first_name_val = $first_name ?? ($user['first_name'] ?? '');
        $text_report = sprintf(
            $textbotlang['Admin']['reportgroup']['testAccountCreated'],
            $from_id,
            $username,
            $username_ac,
            $first_name_val,
            $marzban_list_get['name_panel'],
            $marzban_list_get['time_usertest'],
            $marzban_list_get['val_usertest'],
            $invoice_rand_id,
            $user['agent'],
            $user['number'],
            $timejalali
        );
        $text_report .= "\n\n🔗 <i>" . ($textbotlang['Admin']['reportgroup']['viaDirectLink'] ?? 'ثبت‌شده با لینک مستقیم') . "</i>";

        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $reporttest,
            'text' => $text_report,
            'parse_mode' => "HTML",
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id]]]])
        ]);
    }
    return; 
}

if (isset($text) && strpos($text, "/start buy_") === 0) {
    $full_command = explode(" ", $text)[1]; 
    $parts = explode("_", $full_command);

    if (count($parts) >= 3) {
        $req_product_code = $parts[1];
        $req_panel_code = $parts[2];

        $marzban_panel = select("marzban_panel", "*", "code_panel", $req_panel_code, "select");
        
        if (!$marzban_panel) {
            sendmessage($from_id, $textbotlang['users']['sell']['panelMissing'], null, 'HTML');
            return;
        }

        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code LIMIT 1");
        $stmt->execute([':code' => $req_product_code]);
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$info_product) {
            sendmessage($from_id, $textbotlang['users']['sell']['productNotFound'], null, 'HTML');
            return;
        }

        if ($marzban_panel['type'] == "Manualsale") {
            $stmt = $pdo->prepare("SELECT * FROM manualsell WHERE codepanel = :codepanel AND codeproduct = :codeproduct AND status = 'active'");
            $stmt->bindParam(':codepanel', $marzban_panel['code_panel']);
            $stmt->bindParam(':codeproduct', $info_product['code_product']);
            $stmt->execute();
            if ($stmt->rowCount() == 0) {
                sendmessage($from_id, $textbotlang['users']['sell']['stockFinishedBuyAnother'], null, 'HTML');
                return;
            }
        }

        $priceproduct = $info_product['price_product'];
        $user_discount = isset($user['pricediscount']) ? intval($user['pricediscount']) : 0;
        if ($user_discount != 0) {
            $result = ($priceproduct * $user_discount) / 100;
            $priceproduct = $priceproduct - $result;
        }

        $randomString = bin2hex(random_bytes(2));
        $username_ac = generateUsername($from_id, $marzban_panel['MethodUsername'], $username, $randomString, "quick", $marzban_panel['namecustom'], "none");
        $username_ac = strtolower($username_ac);
        
        $DataUserOut = $ManagePanel->DataUser($marzban_panel['name_panel'], $username_ac);

        if (!isset($usernameinvoice) || !is_array($usernameinvoice)) {
            $usernameinvoice = select("invoice", "username", null, null, "FETCH_COLUMN");
            if (!is_array($usernameinvoice)) $usernameinvoice = [];
        }

        if (isset($DataUserOut['username']) || in_array($username_ac, $usernameinvoice)) {
            $username_ac = rand(1000, 9999) . "_" . $username_ac;
        }

        $json_data = json_encode(
            ['name_panel' => $marzban_panel['name_panel'], 'nameconfig' => 'DirectBuy'], 
            JSON_UNESCAPED_UNICODE
        );
        
        try {
            $sql = "UPDATE user SET step = ?, Processing_value = ?, Processing_value_one = ?, Processing_value_tow = ?, Processing_value_four = ? WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['payment', $json_data, $req_product_code, $username_ac, "1", $from_id]);
        } catch (Exception $e) {
            sendmessage($from_id, $textbotlang['common']['erroroccurred'], null, 'HTML');
            return;
        }

        if (intval($info_product['Volume_constraint']) == 0) $info_product['Volume_constraint'] = $textbotlang['users']['status']['unlimited'];
        if (intval($info_product['Service_time']) == 0) $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
        
        $price_show = number_format($priceproduct);
        $userBalance = number_format($user['Balance'] ?? 0);
        
        $replacements = [
            '{username}' => $username_ac,
            '{name_product}' => $info_product['name_product'],
            '{Service_time}' => $info_product['Service_time'],
            '{note}' => $info_product['note'] ?? '',
            '{price}' => $price_show,
            '{Volume}' => $info_product['Volume_constraint'],
            '{userBalance}' => $userBalance
        ];
        $textin = strtr($textbotlang['textbot']['preInvoice'], $replacements);
        if (intval($info_product['Volume_constraint']) == 0) {
            $textin = str_replace($textbotlang['common']['units']['gb'], "", $textin);
        }

        $payment_keyboard = json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['keyboard']['payAndGetService'], 'callback_data' => "direct_pay_start"]],
            ]
        ]);

        sendmessage($from_id, $textin, $payment_keyboard, 'HTML');
        return; 
    }
}

if (isset($datain) && $datain == "direct_pay_start") {
    config_set('pay_premsg', (string) $from_id, (string) intval($message_id));
    
    $stmtRefresh = $pdo->prepare("SELECT Processing_value, Processing_value_one, Processing_value_tow, Balance, agent, pricediscount, affiliates, number, first_name, number_username FROM user WHERE id = :id LIMIT 1");
    $stmtRefresh->execute([':id' => $from_id]);
    $freshUser = $stmtRefresh->fetch(PDO::FETCH_ASSOC);

    $saved_product_code = isset($freshUser['Processing_value_one']) ? $freshUser['Processing_value_one'] : '';
    if (empty($saved_product_code)) {
        sendmessage($from_id, $textbotlang['users']['sell']['productNotFound'], null, 'HTML');
        return;
    }

    $panel_name = '';
    $json_decoded = json_decode($freshUser['Processing_value'], true);
    if (isset($json_decoded['name_panel'])) {
        $panel_name = $json_decoded['name_panel'];
    } else {
        $stmtP = $pdo->prepare("SELECT Location FROM product WHERE code_product = :code LIMIT 1");
        $stmtP->execute([':code' => $saved_product_code]);
        $tempProd = $stmtP->fetch(PDO::FETCH_ASSOC);
        $panel_name = $tempProd['Location'];
    }

    if (empty($freshUser['agent'])) { $freshUser['agent'] = 'f'; }

    $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code LIMIT 1");
    $stmt->execute([':code' => $saved_product_code]);
    $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$info_product) {
        sendmessage($from_id, $textbotlang['users']['sell']['productNotFound'], null, 'HTML');
        return;
    }

    $priceproduct = $info_product['price_product'];
    $user_discount = isset($freshUser['pricediscount']) ? intval($freshUser['pricediscount']) : 0;
    
    if ($user_discount != 0) {
        $result = ($priceproduct * $user_discount) / 100;
        $priceproduct = $priceproduct - $result;
    }

    $username_ac = $freshUser['Processing_value_tow'];
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $panel_name, "select");
    
    if ($freshUser['Balance'] >= $priceproduct && $priceproduct > 0) {
        if (!deductBalance($freshUser, $priceproduct)) {
            sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
            return;
        }

        $date = (intval($info_product['Service_time']) == 0) ? 0 : strtotime("+" . $info_product['Service_time'] . "days");
        $timestamp = (intval($info_product['Service_time']) == 0) ? 0 : strtotime(date("Y-m-d H:i:s", $date));
        
        $datac = array(
            'expire' => $timestamp,
            'data_limit' => (intval($info_product['Volume_constraint']) == 0) ? 0 : $info_product['Volume_constraint'] * pow(1024, 3),
            'from_id' => $from_id,
            'username' => $username,
            'type' => 'buy'
        );
        
        $date_now = time();
        $randomStringInvoice = bin2hex(random_bytes(4));
        $notifctions = json_encode(['volume' => false, 'time' => false]);
        
        $stmtInv = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, refral, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $status_inv = "active";
        $note_inv = "DirectBuy";
        $refral_inv = $freshUser['affiliates'];
        $stmtInv->execute([
            $from_id, $randomStringInvoice, $username_ac, $date_now, $panel_name,
            $info_product['name_product'], $priceproduct, $info_product['Volume_constraint'],
            $info_product['Service_time'], $status_inv, $note_inv, $refral_inv, $notifctions
        ]);

        $dataoutput = $ManagePanel->createUser($panel_name, "buy", $username_ac, $datac);
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            addBalance($from_id, $priceproduct);
            update("invoice", "Status", "Unsuccessful", "id_invoice", $randomStringInvoice);
            sendmessage($from_id, $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            return;
        }

        $output_config_link = ($marzban_list_get['sublink'] == "onsublink" && !empty($dataoutput['subscription_url'])) ? $dataoutput['subscription_url'] : "";
        $config = "";
        if ($marzban_list_get['config'] == "onconfig" && !empty($dataoutput['configs']) && is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $conf) {
                $conf = trim($conf);
                if ($conf !== '') {
                    $config .= "\n" . $conf;
                }
            }
        }

        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => "helpbtn"],
                ]
            ]
        ]);

        if ($marzban_list_get['type'] == "WGDashboard") {
            $textbotlang['textbot']['afterPay'] = $textbotlang['users']['sell']['created'];
        }
        $textbotlang['textbot']['afterPay'] = ($marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
        
        $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $info_product['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $info_product['Service_time'], $textcreatuser);
        $textcreatuser = str_replace('{volume}', $info_product['Volume_constraint'], $textcreatuser);
        $textcreatuser = str_replace('{price}', number_format($priceproduct), $textcreatuser);
        $textcreatuser = str_replace('{config}', !empty($output_config_link) ? "<code>{$output_config_link}</code>" : "", $textcreatuser);
        $textcreatuser = str_replace('{links}', $config, $textcreatuser);
        $textcreatuser = str_replace('{links2}', $output_config_link, $textcreatuser);
        
        if ($marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
            $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
            update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $randomStringInvoice);
        }

        $sub_link_buy = (!empty($dataoutput['subscription_url']) && filter_var($dataoutput['subscription_url'], FILTER_VALIDATE_URL)) ? $dataoutput['subscription_url'] : $output_config_link;
        sendMessageService($marzban_list_get, $dataoutput['configs'], $sub_link_buy, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $randomStringInvoice, wireguard: $dataoutput['wireguard'] ?? []);
        sendmessage($from_id, $textbotlang['users']['selectoption'], $keyboard, 'HTML');
        step('home', $from_id);

        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($freshUser['number_username']) + 1;
            update("user", "number_username", $value, "id", $from_id);
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
                $value = intval($setting['numbercount']) + 1;
                config_set('setting', "numbercount", $value);
            }
        }

        $stmtCount = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product AND id_user = :id_user");
        $stmtCount->execute([':name_product' => $textbotlang['common']['labels']['testServiceName'], ':id_user' => $from_id]);
        $textonebuy = ($stmtCount->rowCount() <= 1) ? $textbotlang['common']['labels']['firstPurchaseAlt'] : "";
        $balanceformatsellbefore = number_format($freshUser['Balance'], 0);
        $balanceformatsell = number_format($freshUser['Balance'] - $priceproduct, 0);
        $timejalali = jdate('Y/m/d H:i:s');
        $first_name_val = $first_name ?? ($freshUser['first_name'] ?? '');
        
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreated'], $textonebuy, $from_id, $username, $username_ac, $first_name_val, $panel_name, $info_product['name_product'], $info_product['Service_time'], $info_product['Volume_constraint'], $balanceformatsellbefore, $balanceformatsell, $randomStringInvoice, $freshUser['agent'], $freshUser['number'] ?? '', $info_product['category'] ?? '', $info_product['price_product'], number_format($priceproduct), $timejalali);
        $text_report .= "\n\n🔗 <i>" . ($textbotlang['Admin']['reportgroup']['viaDirectLink'] ?? 'ثبت‌شده با لینک مستقیم') . "</i>";
        
        if (strlen($setting['Channel_Report']) > 0) {
            $buyreport = config_get('topic', 'buyreport') ?? 0;
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $buyreport,
                'text' => $text_report,
                'parse_mode' => "HTML",
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id]]]])
            ]);
        }
        return;
    }
    
    $payable_amount = $priceproduct - $freshUser['Balance'];
    if ($payable_amount < 0) $payable_amount = 0;

    $sql = "UPDATE user SET Processing_value = ? WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$payable_amount, $from_id]);

    $stmtCard = $pdo->query("SELECT * FROM card_number ORDER BY RAND() LIMIT 1");
    $card_info = $stmtCard ? $stmtCard->fetch(PDO::FETCH_ASSOC) : null;
    
    if ($card_info) {
        $card_number = $card_info['cardnumber'];
        $PaySettingname = $card_info['namecard'];
        $valueprice = number_format($payable_amount);

        $date_now = time();
        $randomStringInvoice = bin2hex(random_bytes(4)); 
        $notifctions = json_encode(['volume' => false, 'time' => false]);
        
        $stmtInv = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, refral, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $status_inv = "unpaid";
        $note_inv = "DirectBuy";
        $refral_inv = $freshUser['affiliates'];
        
        $stmtInv->execute([
            $from_id, 
            $randomStringInvoice, 
            $username_ac, 
            $date_now, 
            $panel_name, 
            $info_product['name_product'], 
            $priceproduct, 
            $info_product['Volume_constraint'], 
            $info_product['Service_time'], 
            $status_inv, 
            $note_inv, 
            $refral_inv, 
            $notifctions
        ]);

        $invoice_ref = "getconfigafterpay|$username_ac";
        $dateacc = date('Y/m/d H:i:s');
        $randomStringOrder = bin2hex(random_bytes(5));
        
        $forappEnabled = config_get('pay', 'forapp_status', 'offforapp') === 'onforapp';
        $forappManualReceipt = config_get('pay', 'forapp_manual_receipt', 'on') === 'on';
        $forappUnit = config_get('pay', 'forapp_unit', 'rial') === 'toman' ? 'toman' : 'rial';
        $forappWindowMin = max(5, min(1440, intval(config_get('pay', 'forapp_window_min', '30'))));
        if ($forappEnabled) {
            $payable_amount = forapp_unique_card_amount(intval($payable_amount), $forappWindowMin);
            $valueprice = number_format($payable_amount);
        }
        $price_copy = (string) ($forappEnabled && $forappUnit === 'toman' ? intval($payable_amount) : (intval($payable_amount) * 10));

        $preMsgId = $forappEnabled ? intval(config_get('pay_premsg', (string) $from_id, '0')) : 0;
        $preMsgMarker = $preMsgId > 0 ? ('pre_msg:' . $preMsgId) : null;
        $stmtPay = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,id_invoice,dec_not_confirmed) VALUES (?,?,?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "cart to cart";
        $stmtPay->execute([$from_id, $randomStringOrder, $dateacc, $payable_amount, $payment_Status, $Payment_Method, $invoice_ref, $preMsgMarker]);
        if ($preMsgId > 0) {
            config_set('pay_premsg', (string) $from_id, '0');
        }

        $forappFooter = $forappManualReceipt
            ? '📎 در صورت واریز مبلغ متفاوت یا عدم تایید خودکار، از دکمه «ارسال دستی رسید» استفاده کنید.'
            : '💬 در صورت واریز مبلغ متفاوت یا عدم تایید خودکار، با پشتیبانی در ارتباط باشید.';
        $replacements = [
            '{price}' => $valueprice,
            '{price_rial}' => number_format(intval($payable_amount) * 10),
            '{card_number}' => $card_number,
            '{name_card}' => $PaySettingname,
            '{minutes}' => $forappWindowMin,
            '{footer}' => $forappFooter,
        ];
        $textcart = strtr($forappEnabled ? $textbotlang['textbot']['cartForapp'] : $textbotlang['textbot']['cart'], $replacements);
        $receiptBtnLabel = $forappEnabled ? $textbotlang['keyboard']['sendReceiptManually'] : $textbotlang['keyboard']['paidSendReceipt'];
        $inlineRows = [
            [
                ['text' => $textbotlang['keyboard']['copyCardNumber'], 'copy_text' => ["text" => (string) $card_number]],
                ['text' => $textbotlang['keyboard']['copyAmount'], 'copy_text' => ["text" => $price_copy]]
            ],
        ];
        if (!$forappEnabled || $forappManualReceipt) {
            $inlineRows[] = [
                ['text' => $receiptBtnLabel, 'callback_data' => "sendresidcart-" . $randomStringOrder]
            ];
        }
        if ($forappEnabled) {
            $inlineRows[] = [
                ['text' => 'انصراف', 'callback_data' => "cancelforapp-" . $randomStringOrder]
            ];
        }
        $sendresidcart = json_encode(['inline_keyboard' => $inlineRows]);
        
        $sql = "UPDATE user SET step = 'cart_to_cart_user' WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$from_id]);
        
        deletemessage($from_id, $message_id);
        $cardMsgResponse = sendmessage($from_id, $textcart, $sendresidcart, 'HTML');
        updatePaymentMessageId($cardMsgResponse, $randomStringOrder);
        return; 
    } else {
        sendmessage($from_id, $textbotlang['users']['Balance']['noActiveCard'], null, 'HTML');
    }
}
?>
