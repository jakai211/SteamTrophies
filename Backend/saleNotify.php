<?php
//sale alerts for the wishlist
//also emails the user when the mail setup (sendMail.php) is on this machine

function doNotifySales($since)
{
    $canEmail = false;
    if (file_exists(__DIR__ . '/sendMail.php') && file_exists(__DIR__ . '/vendor/autoload.php'))
    {
        require_once(__DIR__ . '/sendMail.php');
        $canEmail = true;
    }

    $mydb = connectDB();
    $mydb->set_charset("utf8mb4");

    // finds the games that were just saved and are on sale or got cheaper
    $stmt = $mydb->prepare("SELECT p.app_id, g.name, p.final_cents, p.discount_percent
                            FROM game_prices p
                            JOIN games g ON g.app_id = p.app_id
                            WHERE p.price_updated_at >= ?
                              AND p.has_price = 1
                              AND ((p.previous_final_cents IS NULL AND p.discount_percent > 0)
                                   OR p.final_cents < p.previous_final_cents)");
    $stmt->bind_param("i", $since);
    $stmt->execute();
    $games = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $count = 0;
    $now = time();

    foreach ($games as $game)
    {
        $appId = (int)$game['app_id'];
        $price = "$" . number_format($game['final_cents'] / 100, 2); 

        if ($game['discount_percent'] > 0)
        {
            $message = $game['name'] . " is on sale: " . $game['discount_percent'] . "% off, now " . $price;
        }
        else
        {
            $message = $game['name'] . " dropped in price, now " . $price;
        }

        $stmt = $mydb->prepare("SELECT w.user_id, u.email
                                FROM wishlist_items w
                                JOIN users u ON u.id = w.user_id
                                WHERE w.app_id = ? AND w.notify = 1");
        $stmt->bind_param("i", $appId);
        $stmt->execute();
        $watchers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($watchers as $watcher)
        {
            $userId = (int)$watcher['user_id'];

            //to not send the same unread alert twice
            $check = $mydb->prepare("SELECT id FROM notifications WHERE user_id = ? AND app_id = ? AND message = ? AND is_read = 0");
            $check->bind_param("iis", $userId, $appId, $message);
            $check->execute();
            if ($check->get_result()->num_rows > 0)
            {
                continue;
            }

            $insert = $mydb->prepare("INSERT INTO notifications (user_id, app_id, message, created_at) VALUES (?, ?, ?, ?)");
            $insert->bind_param("iisi", $userId, $appId, $message, $now);
            $insert->execute();
            $count++;

            if ($canEmail && !empty($watcher['email']))
            {
                $body = $message . "\n\nOpen SteamTrophies to see your alerts.";
                sendMail($watcher['email'], "SteamTrophies price alert", $body);
            }
        }
    }

    return $count;
}
?>