<?php
// ═══════════════════════════════════════════════════════════
//  تیکت داخلی — Karasani CRM
//  همهٔ کارکنان یک شرکت می‌توانند به هم تیکت بفرستند.
//  گیرنده می‌تواند شخص مشخص یا یک نقش باشد.
// ═══════════════════════════════════════════════════════════

const TK_ROLES = ['manager','marketing','supervisor','warehouse',
                  'dispatcher','accountant','driver','visitor'];
const TK_LABELS = [
    'manager'=>'مدیرکل', 'marketing'=>'سرپرست فروش', 'supervisor'=>'سرپرست تبلیغات',
    'warehouse'=>'سرپرست انبار', 'dispatcher'=>'سرپرست پخش',
    'accountant'=>'حسابداری', 'driver'=>'راننده', 'visitor'=>'ویزیتور',
];

/** شرط SQL: تیکت‌هایی که این کاربر طرف آن است */
function tk_scope(array $u): array {
    return [
        "(t.from_user_id = ? OR t.to_user_id = ? OR (t.to_role IS NOT NULL AND t.to_role = ?))",
        [(int)$u['uid'], (int)$u['uid'], $u['role']],
    ];
}

/** آیا این کاربر گیرندهٔ تیکت است */
function tk_is_recipient(array $t, array $u): bool {
    if ((int)($t['to_user_id'] ?? 0) === (int)$u['uid']) return true;
    if (!empty($t['to_role']) && $t['to_role'] === $u['role']) return true;
    return false;
}

/** شمارش خوانده‌نشده‌ها */
function tk_unread(array $u): int {
    [$w, $p] = tk_scope($u);
    $sql = "SELECT COUNT(*) FROM tickets t
            LEFT JOIN ticket_reads r ON r.ticket_id = t.id AND r.user_id = ?
            WHERE t.company_id = ? AND $w
              AND t.from_user_id <> ?
              AND (r.read_at IS NULL OR t.updated_at > r.read_at)";
    $st = db()->prepare($sql);
    $st->execute(array_merge([(int)$u['uid'], (int)$u['cid']], $p, [(int)$u['uid']]));
    return (int)$st->fetchColumn();
}


// ───────── GET /api/tickets/unread ─────────  شمارندهٔ زنگوله
if ($method === 'GET' && $id === 'unread') {
    $u = require_role(...TK_ROLES);
    if (empty($u['cid'])) json_success(['count' => 0]);
    json_success(['count' => tk_unread($u)]);
}


// ───────── GET /api/tickets/peers ─────────  گیرندگان ممکن
if ($method === 'GET' && $id === 'peers') {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['users' => [], 'roles' => []]);

    $st = db()->prepare("SELECT id, full_name, role FROM users
                         WHERE company_id = ? AND status = 'active' AND id <> ?
                         ORDER BY FIELD(role,'manager','marketing','supervisor',
                                        'warehouse','dispatcher','accountant','driver','visitor'),
                                  full_name");
    $st->execute([$cid, (int)$u['uid']]);
    $users = [];
    foreach ($st->fetchAll() as $r) {
        $users[] = ['id' => (int)$r['id'], 'name' => $r['full_name'],
                    'role' => $r['role'], 'role_label' => TK_LABELS[$r['role']] ?? $r['role']];
    }

    // نقش‌هایی که واقعاً کاربر فعال دارند
    $rs = db()->prepare("SELECT role, COUNT(*) n FROM users
                         WHERE company_id = ? AND status='active' AND role <> 'superadmin'
                         GROUP BY role");
    $rs->execute([$cid]);
    $roles = [];
    foreach ($rs->fetchAll() as $r) {
        if (($r['role'] === $u['role']) && (int)$r['n'] <= 1) continue;  // تنها خودش
        $roles[] = ['role' => $r['role'], 'label' => TK_LABELS[$r['role']] ?? $r['role'],
                    'count' => (int)$r['n']];
    }

    $unit = max(1, (int) get_setting('sms_unit_price', 550));
    json_success(['users' => $users, 'roles' => $roles,
                  'sms_unit_price' => $unit,
                  'sms_enabled' => get_setting('ticket_sms_enabled','1') === '1']);
}


// ───────── GET /api/tickets ─────────  فهرست
if ($method === 'GET' && !$id) {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['tickets' => []]);

    $box    = $_GET['box']    ?? 'all';       // all | inbox | sent
    $status = $_GET['status'] ?? '';

    [$w, $p] = tk_scope($u);
    $params = array_merge([(int)$u['uid'], $cid], $p);
    $extra  = '';

    if ($box === 'inbox') {
        $extra = " AND t.from_user_id <> ? AND (t.to_user_id = ? OR t.to_role = ?)";
        $params = array_merge($params, [(int)$u['uid'], (int)$u['uid'], $u['role']]);
    } elseif ($box === 'sent') {
        $extra = " AND t.from_user_id = ?";
        $params[] = (int)$u['uid'];
    }
    if (in_array($status, ['open','answered','closed'], true)) {
        $extra .= " AND t.status = ?";
        $params[] = $status;
    }

    $sql = "SELECT t.*,
                   uf.full_name AS from_name, uf.role AS from_role,
                   ut.full_name AS to_name,
                   (SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = t.id) AS reply_count,
                   (SELECT body FROM ticket_replies WHERE ticket_id = t.id
                    ORDER BY id DESC LIMIT 1) AS last_body,
                   r.read_at,
                   (r.read_at IS NULL OR t.updated_at > r.read_at) AS is_unread
            FROM tickets t
            JOIN users uf ON uf.id = t.from_user_id
            LEFT JOIN users ut ON ut.id = t.to_user_id
            LEFT JOIN ticket_reads r ON r.ticket_id = t.id AND r.user_id = ?
            WHERE t.company_id = ? AND $w $extra
            ORDER BY t.updated_at DESC LIMIT 200";

    $st = db()->prepare($sql);
    $st->execute($params);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'         => (int)$r['id'],
            'subject'    => $r['subject'],
            'priority'   => (int)$r['priority'],
            'status'     => $r['status'],
            'from_id'    => (int)$r['from_user_id'],
            'from_name'  => $r['from_name'],
            'from_role'  => TK_LABELS[$r['from_role']] ?? $r['from_role'],
            'to_name'    => $r['to_name'] ?: (TK_LABELS[$r['to_role']] ?? '—'),
            'to_role'    => $r['to_role'],
            'replies'    => (int)$r['reply_count'],
            'last'       => mb_substr((string)$r['last_body'], 0, 90),
            'unread'     => ((int)$r['from_user_id'] !== (int)$u['uid']) && (int)$r['is_unread'] === 1,
            'is_mine'    => (int)$r['from_user_id'] === (int)$u['uid'],
            'created_at' => $r['created_at'],
            'updated_at' => $r['updated_at'],
        ];
    }
    json_success(['tickets' => $out, 'unread' => tk_unread($u)]);
}


// ───────── GET /api/tickets/{id} ─────────  جزئیات + علامت خوانده‌شده
if ($method === 'GET' && $id && ctype_digit((string)$id)) {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    [$w, $p] = tk_scope($u);
    $st = db()->prepare("SELECT t.*, uf.full_name AS from_name, uf.role AS from_role,
                                ut.full_name AS to_name
                         FROM tickets t
                         JOIN users uf ON uf.id = t.from_user_id
                         LEFT JOIN users ut ON ut.id = t.to_user_id
                         WHERE t.id = ? AND t.company_id = ? AND $w LIMIT 1");
    $st->execute(array_merge([(int)$id, $cid], $p));
    $t = $st->fetch();
    if (!$t) json_error('تیکت یافت نشد یا دسترسی ندارید', 404);

    $rs = db()->prepare("SELECT r.*, u.full_name, u.role FROM ticket_replies r
                         JOIN users u ON u.id = r.user_id
                         WHERE r.ticket_id = ? ORDER BY r.id");
    $rs->execute([(int)$id]);
    $replies = [];
    foreach ($rs->fetchAll() as $r) {
        $ig = db()->prepare("SELECT id, width, height FROM ticket_images
                             WHERE reply_id = ? ORDER BY id");
        $ig->execute([(int)$r['id']]);
        $imgs = [];
        foreach ($ig->fetchAll() as $x) {
            $imgs[] = ['id' => (int)$x['id'], 'w' => (int)$x['width'], 'h' => (int)$x['height']];
        }

        $replies[] = [
            'images'  => $imgs,
            'id'      => (int)$r['id'],
            'body'    => $r['body'],
            'user_id' => (int)$r['user_id'],
            'name'    => $r['full_name'],
            'role'    => TK_LABELS[$r['role']] ?? $r['role'],
            'is_mine' => (int)$r['user_id'] === (int)$u['uid'],
            'at'      => $r['created_at'],
        ];
    }

    // خوانده‌شده
    db()->prepare("INSERT INTO ticket_reads (ticket_id, user_id, read_at)
                   VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE read_at = NOW()")
        ->execute([(int)$id, (int)$u['uid']]);

    json_success(['ticket' => [
        'id'        => (int)$t['id'],
        'subject'   => $t['subject'],
        'priority'  => (int)$t['priority'],
        'status'    => $t['status'],
        'from_name' => $t['from_name'],
        'from_role' => TK_LABELS[$t['from_role']] ?? $t['from_role'],
        'to_name'   => $t['to_name'] ?: (TK_LABELS[$t['to_role']] ?? '—'),
        'is_mine'   => (int)$t['from_user_id'] === (int)$u['uid'],
        'can_close' => tk_is_recipient($t, $u) || (int)$t['from_user_id'] === (int)$u['uid'],
        'created_at'=> $t['created_at'],
    ], 'replies' => $replies, 'unread' => tk_unread($u)]);
}


// ───────── POST /api/tickets ─────────  تیکت جدید
if ($method === 'POST' && !$id) {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b       = get_body();
    $subject = trim((string)($b['subject'] ?? ''));
    $body    = trim((string)($b['body'] ?? ''));
    $prio    = (int)($b['priority'] ?? 1);
    $toUser  = (int)($b['to_user_id'] ?? 0) ?: null;
    $toRole  = trim((string)($b['to_role'] ?? '')) ?: null;
    $wantSms = !empty($b['sms']);

    if (mb_strlen($subject) < 3)  json_error('موضوع تیکت الزامی است');
    if (mb_strlen($body) < 3)     json_error('متن تیکت الزامی است');
    if (!$toUser && !$toRole)     json_error('گیرنده را انتخاب کنید');
    if ($prio < 1 || $prio > 3)   $prio = 1;

    // اعتبار گیرنده
    if ($toUser) {
        $c = db()->prepare("SELECT id FROM users WHERE id=? AND company_id=? AND status='active'");
        $c->execute([$toUser, $cid]);
        if (!$c->fetchColumn()) json_error('گیرنده در شرکت شما یافت نشد');
        $toRole = null;
    } else {
        if (!in_array($toRole, TK_ROLES, true)) json_error('نقش گیرنده نامعتبر است');
        $c = db()->prepare("SELECT COUNT(*) FROM users
                            WHERE company_id=? AND role=? AND status='active' AND id<>?");
        $c->execute([$cid, $toRole, (int)$u['uid']]);
        if (!(int)$c->fetchColumn()) json_error('کاربر فعالی با این نقش وجود ندارد');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO tickets
            (company_id, from_user_id, to_user_id, to_role, subject, priority)
            VALUES (?,?,?,?,?,?)")
            ->execute([$cid, (int)$u['uid'], $toUser, $toRole,
                       mb_substr($subject, 0, 200), $prio]);
        $tid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, body) VALUES (?,?,?)")
            ->execute([$tid, (int)$u['uid'], mb_substr($body, 0, 5000)]);
        $rid = (int)$pdo->lastInsertId();

        // ═══ ticket-img-v1 — عکس‌های پیوست ═══
        $imgs = (isset($b['images']) && is_array($b['images'])) ? $b['images'] : [];
        if ($imgs) {
            $ir = tk_save_images($imgs, $rid, $tid, $cid, (int)$u['uid']);
            if (!empty($ir['error'])) error_log('TICKET[img] ' . $ir['error']);
        }

        // فرستنده خودش خوانده حساب می‌شود
        $pdo->prepare("INSERT INTO ticket_reads (ticket_id, user_id) VALUES (?,?)
                       ON DUPLICATE KEY UPDATE read_at = NOW()")
            ->execute([$tid, (int)$u['uid']]);

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('TICKET[create_fail] ' . $e->getMessage());
        json_error('ثبت تیکت ناموفق بود', 500);
    }

    // ── پیامک اختیاری، خارج از تراکنش ──
    $sms = ['sent' => 0, 'error' => null];
    if ($wantSms && get_setting('ticket_sms_enabled','1') === '1') {
        $sms = tk_notify_sms($cid, $tid, $toUser, $toRole, $u, $subject);
    }

    json_success(['id' => $tid, 'sms' => $sms], 'تیکت ثبت شد');
}


// ───────── POST /api/tickets/{id}/reply ─────────
if ($method === 'POST' && $id && ctype_digit((string)$id) && ($parts[2] ?? '') === 'reply') {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $b = get_body();
    $body = trim((string)($b['body'] ?? ''));
    if (mb_strlen($body) < 2) json_error('متن پاسخ الزامی است');

    [$w, $p] = tk_scope($u);
    $st = db()->prepare("SELECT t.* FROM tickets t
                         WHERE t.id=? AND t.company_id=? AND $w LIMIT 1");
    $st->execute(array_merge([(int)$id, $cid], $p));
    $t = $st->fetch();
    if (!$t) json_error('تیکت یافت نشد یا دسترسی ندارید', 404);
    if ($t['status'] === 'closed') json_error('این تیکت بسته شده است');

    db()->prepare("INSERT INTO ticket_replies (ticket_id, user_id, body) VALUES (?,?,?)")
        ->execute([(int)$id, (int)$u['uid'], mb_substr($body, 0, 5000)]);
    $rid2 = (int) db()->lastInsertId();

    // ═══ ticket-img-v1 — عکس‌های پیوست ═══
    $imgs2 = (isset($b['images']) && is_array($b['images'])) ? $b['images'] : [];
    $imgErr = null;
    if ($imgs2) {
        $ir2 = tk_save_images($imgs2, $rid2, (int)$id, $cid, (int)$u['uid']);
        $imgErr = $ir2['error'] ?? null;
    }

    $newStatus = ((int)$t['from_user_id'] === (int)$u['uid']) ? 'open' : 'answered';
    db()->prepare("UPDATE tickets SET status=?, updated_at=NOW() WHERE id=?")
        ->execute([$newStatus, (int)$id]);

    db()->prepare("INSERT INTO ticket_reads (ticket_id, user_id) VALUES (?,?)
                   ON DUPLICATE KEY UPDATE read_at = NOW()")
        ->execute([(int)$id, (int)$u['uid']]);

    json_success(['status' => $newStatus, 'img_error' => $imgErr], 'پاسخ ثبت شد');
}


// ───────── POST /api/tickets/{id}/close ─────────
if ($method === 'POST' && $id && ctype_digit((string)$id) && ($parts[2] ?? '') === 'close') {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    [$w, $p] = tk_scope($u);
    $st = db()->prepare("SELECT t.* FROM tickets t WHERE t.id=? AND t.company_id=? AND $w LIMIT 1");
    $st->execute(array_merge([(int)$id, $cid], $p));
    $t = $st->fetch();
    if (!$t) json_error('تیکت یافت نشد', 404);

    db()->prepare("UPDATE tickets SET status='closed', closed_at=NOW() WHERE id=?")
        ->execute([(int)$id]);
    json_success([], 'تیکت بسته شد');
}


/** پیامک اطلاع‌رسانی — هزینه از کیف پول شرکت */
function tk_notify_sms(int $cid, int $tid, ?int $toUser, ?string $toRole,
                       array $from, string $subject): array {
    try {
        if ($toUser) {
            $q = db()->prepare("SELECT phone FROM users WHERE id=? AND status='active'");
            $q->execute([$toUser]);
        } else {
            $q = db()->prepare("SELECT phone FROM users
                                WHERE company_id=? AND role=? AND status='active' AND id<>?");
            $q->execute([$cid, $toRole, (int)$from['uid']]);
        }
        $phones = array_filter(array_column($q->fetchAll(), 'phone'));
        if (!$phones) return ['sent'=>0, 'error'=>'شماره‌ای برای اطلاع‌رسانی نبود'];

        $unit = max(1, (int) get_setting('sms_unit_price', 550));
        $need = $unit * count($phones);
        if (wallet_balance($cid) < $need) {
            return ['sent'=>0, 'error'=>'اعتبار پیامک کافی نیست (' . number_format($need) . ' تومان لازم است)'];
        }

        require_once __DIR__ . '/../homa_sms.php';
        $text = 'تیکت جدید در کاراسانی' . "\n"
              . 'از: ' . mb_substr($from['name'] ?? 'همکار', 0, 30) . "\n"
              . 'موضوع: ' . mb_substr($subject, 0, 50) . "\n"
              . 'برای پاسخ به پنل خود وارد شوید.';

        $sent = 0;
        foreach ($phones as $ph) {
            $r = homa_send_sms($ph, $text);
            if (!empty($r['ok'])) {
                $sent++;
                wallet_charge($cid, $unit, 'اطلاع‌رسانی تیکت #' . $tid, 'ticket:' . $tid);
            }
        }
        if ($sent) db()->prepare("UPDATE tickets SET sms_sent=1 WHERE id=?")->execute([$tid]);
        return ['sent'=>$sent, 'error'=>$sent ? null : 'ارسال پیامک ناموفق بود'];

    } catch (Exception $e) {
        error_log('TICKET[sms_fail] ' . $e->getMessage());
        return ['sent'=>0, 'error'=>'خطا در ارسال پیامک'];
    }
}



// ═══════════════════════════════════════════════════════════
//  پیوست عکس — ticket-img-v1
// ═══════════════════════════════════════════════════════════

/** فضای مصرف‌شدهٔ شرکت به بایت */
function tk_used_bytes(int $cid): int {
    $q = db()->prepare("SELECT COALESCE(SUM(bytes),0) FROM ticket_images WHERE company_id = ?");
    $q->execute([$cid]);
    return (int)$q->fetchColumn();
}

/**
 * ذخیرهٔ عکس‌های یک پیام.
 * @return array ['saved'=>int, 'error'=>?string]
 */
function tk_save_images(array $images, int $replyId, int $ticketId, int $cid, int $uid): array {
    if (!$images) return ['saved' => 0, 'error' => null];

    $maxN = max(1, (int) get_setting('ticket_img_max_per_msg', 3));
    if (count($images) > $maxN) $images = array_slice($images, 0, $maxN);

    $quota = max(1, (int) get_setting('ticket_img_quota_mb', 500)) * 1024 * 1024;
    $used  = tk_used_bytes($cid);

    $dir = __DIR__ . '/../../private/tickets/' . $cid;
    if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
        return ['saved' => 0, 'error' => 'ساخت پوشهٔ ذخیره ناموفق بود'];
    }

    $saved = 0;
    foreach ($images as $data) {
        if (!is_string($data) || strpos($data, 'base64,') === false) continue;

        [$meta, $b64] = explode('base64,', $data, 2);
        $bin = base64_decode($b64, true);
        if ($bin === false) continue;

        $len = strlen($bin);
        if ($len > 3 * 1024 * 1024) continue;              // هر عکس حداکثر ۳ مگابایت
        if ($used + $len > $quota) {
            return ['saved' => $saved,
                    'error' => 'سهمیهٔ فضای عکس شرکت پر شده است (' .
                               (int)($quota / 1048576) . ' مگابایت)'];
        }

        // فقط تصویر واقعی
        $info = @getimagesizefromstring($bin);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) continue;
        $ext = ['jpg', 'png', 'webp'][array_search($info[2],
               [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)];

        $name = 't' . $ticketId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $bin) === false) continue;

        db()->prepare("INSERT INTO ticket_images
            (reply_id, ticket_id, company_id, user_id, path, bytes, width, height)
            VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$replyId, $ticketId, $cid, $uid,
                       $cid . '/' . $name, $len, $info[0], $info[1]]);

        $used += $len;
        $saved++;
    }
    return ['saved' => $saved, 'error' => null];
}


// ───────── GET /api/tickets/img/{id} ─────────  نمایش عکس محافظت‌شده
if ($method === 'GET' && $id === 'img' && !empty($parts[2]) && ctype_digit((string)$parts[2])) {
    $u = require_role(...TK_ROLES);
    $imgId = (int)$parts[2];

    [$w, $p] = tk_scope($u);
    $st = db()->prepare("SELECT i.path FROM ticket_images i
                         JOIN tickets t ON t.id = i.ticket_id
                         WHERE i.id = ? AND i.company_id = ? AND $w LIMIT 1");
    $st->execute(array_merge([$imgId, (int)$u['cid']], $p));
    $rel = $st->fetchColumn();
    if (!$rel) { http_response_code(404); exit; }

    $file = __DIR__ . '/../../private/tickets/' . $rel;
    if (!is_file($file)) { http_response_code(404); exit; }

    $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = ['jpg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][$ext] ?? 'image/jpeg';

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}


// ───────── GET /api/tickets/quota ─────────  فضای مصرفی
if ($method === 'GET' && $id === 'quota') {
    $u = require_role(...TK_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $quota = max(1, (int) get_setting('ticket_img_quota_mb', 500));
    $used  = $cid ? tk_used_bytes($cid) : 0;
    json_success([
        'used_mb'  => round($used / 1048576, 1),
        'quota_mb' => $quota,
        'percent'  => min(100, round($used / ($quota * 1048576) * 100)),
        'max_per_msg' => max(1, (int) get_setting('ticket_img_max_per_msg', 3)),
    ]);
}

json_error('مسیر یافت نشد', 404);
