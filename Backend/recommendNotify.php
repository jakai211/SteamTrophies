<?php
function doGetRecommendations($sessionId)
{
    $mydb = connectDB();
    $mydb->set_charset("utf8mb4");

    $userId = getUserIdFromSession($sessionId);
    if ($userId === false)
    {
        return "session invalid";
    }

    $linked = false;
    $steamId = "";
    $stmt = $mydb->prepare("SELECT steam_id FROM user_steam_links WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $link = $stmt->get_result()->fetch_assoc();
    if ($link)
    {
        $linked = true;
        $steamId = $link['steam_id'];
    }

    $games = array();
    $kind = "similar";

    if ($linked)
    {
        $stmt = $mydb->prepare("SELECT g.app_id, g.name, COUNT(*) AS score
                                FROM player_games mine
                                JOIN player_games other ON other.app_id = mine.app_id
                                     AND other.steam_id <> mine.steam_id
                                     AND other.in_owned_library = 1
                                JOIN player_games rec ON rec.steam_id = other.steam_id
                                     AND rec.in_owned_library = 1
                                JOIN games g ON g.app_id = rec.app_id
                                WHERE mine.steam_id = ?
                                  AND mine.in_owned_library = 1
                                  AND g.name <> ''
                                  AND rec.app_id NOT IN (SELECT app_id FROM player_games
                                                         WHERE steam_id = ? AND in_owned_library = 1)
                                GROUP BY g.app_id, g.name
                                ORDER BY score DESC, g.name ASC
                                LIMIT 12");
        $stmt->bind_param("ss", $steamId, $steamId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc())
        {
            $game = array();
            $game['appId'] = (int)$row['app_id'];
            $game['name'] = $row['name'];
            $game['reason'] = "Players with games like yours own this";
            $games[] = $game;
        }
    }

    if (count($games) == 0)
    {
        $kind = "toprated";

        $stmt = $mydb->prepare("SELECT g.app_id, g.name, AVG(r.rating) AS avg_rating
                                FROM user_reviews r
                                JOIN games g ON g.app_id = r.app_id
                                WHERE g.name <> ''
                                  AND r.app_id NOT IN (SELECT app_id FROM player_games
                                                       WHERE steam_id = ? AND in_owned_library = 1)
                                GROUP BY g.app_id, g.name
                                HAVING AVG(r.rating) >= 4
                                ORDER BY avg_rating DESC, g.name ASC
                                LIMIT 12");
        $stmt->bind_param("s", $steamId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc())
        {
            $game = array();
            $game['appId'] = (int)$row['app_id'];
            $game['name'] = $row['name'];
            $game['reason'] = "Rated " . round($row['avg_rating'], 1) . " / 5 by SteamTrophies users";
            $games[] = $game;
        }
    }

    return array("linked" => $linked, "kind" => $kind, "games" => $games);
}

//if this game is on someone's wishlist with the bell on they will get an alert
function doNotifyWatchers($sessionId, $appId)
{
    $mydb = connectDB();
    $mydb->set_charset("utf8mb4");

    $writerId = getUserIdFromSession($sessionId);
    if ($writerId === false)
    {
        return;
    }

    $stmt = $mydb->prepare("SELECT name FROM games WHERE app_id = ?");
    $stmt->bind_param("i", $appId);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    if (!$game)
    {
        return;
    }
    $message = "New review on " . $game['name'];

    $stmt = $mydb->prepare("SELECT user_id FROM wishlist_items WHERE app_id = ? AND notify = 1 AND user_id <> ?");
    $stmt->bind_param("ii", $appId, $writerId);
    $stmt->execute();
    $watchers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $now = time();
    foreach ($watchers as $watcher)
    {
        $watcherId = (int)$watcher['user_id'];

        //only one unread alert per game, so a review that gets edited a lot does not spam
        $check = $mydb->prepare("SELECT id FROM notifications WHERE user_id = ? AND app_id = ? AND is_read = 0");
        $check->bind_param("ii", $watcherId, $appId);
        $check->execute();
        if ($check->get_result()->num_rows > 0)
        {
            continue;
        }

        $insert = $mydb->prepare("INSERT INTO notifications (user_id, app_id, message, created_at) VALUES (?, ?, ?, ?)");
        $insert->bind_param("iisi", $watcherId, $appId, $message, $now);
        $insert->execute();
    }
}

function doGetNotifications($sessionId)
{
    $mydb = connectDB();
    $mydb->set_charset("utf8mb4");

    $userId = getUserIdFromSession($sessionId);
    if ($userId === false)
    {
        return "session invalid";
    }

    $stmt = $mydb->prepare("SELECT id, app_id, message, created_at, is_read
                            FROM notifications
                            WHERE user_id = ?
                            ORDER BY created_at DESC, id DESC
                            LIMIT 30");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();

    $items = array();
    while ($row = $result->fetch_assoc())
    {
        $item = array();
        $item['id'] = (int)$row['id'];
        $item['appId'] = (int)$row['app_id'];
        $item['message'] = $row['message'];
        $item['createdAt'] = (int)$row['created_at'];
        $item['isRead'] = ((int)$row['is_read'] == 1);
        $items[] = $item;
    }

    $stmt = $mydb->prepare("SELECT COUNT(*) AS total FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $count = $stmt->get_result()->fetch_assoc();
    $unread = (int)$count['total'];

    return array("unread" => $unread, "items" => $items);
}

// marks all of the users alerts as read
function doMarkNotificationsRead($sessionId)
{
    $mydb = connectDB();

    $userId = getUserIdFromSession($sessionId);
    if ($userId === false)
    {
        return "session invalid";
    }

    $stmt = $mydb->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();

    return true;
}

function handleExtras($request)
{
    $sessionId = $request['sessionId'] ?? '';

    switch ($request['type'])
    {
        case "get_recommendations":
            $result = doGetRecommendations($sessionId);
            if (is_array($result))
            {
                $result['success'] = true;
                $result['message'] = "recommendations loaded";
                return $result;
            }
            return array("success" => false, "message" => $result);

        case "get_notifications":
            $result = doGetNotifications($sessionId);
            if (is_array($result))
            {
                $result['success'] = true;
                $result['message'] = "notifications loaded";
                return $result;
            }
            return array("success" => false, "message" => $result);

        case "mark_notifications_read":
            $result = doMarkNotificationsRead($sessionId);
            if ($result === true)
            {
                return array("success" => true, "message" => "marked as read");
            }
            return array("success" => false, "message" => $result);
    }

    return array("success" => false, "message" => "Unknown request type");
}
?>