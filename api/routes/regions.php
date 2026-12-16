<?php
// API مناطق کاربران (user_regions)
function region_within($owned, $prov, $county, $district) {
    foreach ($owned as $r) {
        if ($r['province'] !== $prov) continue;
        if (empty($r['county'])) return true;
        if ($r['county'] !== $county) continue;
        if (empty($r['district'])) return true;
        if ($r['district'] === $district) return true;
    }
    return false;
}

if ($method === 'GET' && !$id) {
    $user = require_role('superadmin','manager','marketing','supervisor','warehouse','dispatcher','visitor');
    $target = $_GET['user_id'] ?? $user['uid'];
    $stmt = db()->prepare("SELECT * FROM user_regions WHERE user_id = ? ORDER BY province, county, district");
    $stmt->execute([$target]);
    json_success(['regions' => $stmt->fetchAll()]);
}

if ($method === 'POST' && !$id) {
    $user = require_role('superadmin','manager','marketing');
    $body = get_body();
    $target_user = (int)($body['user_id'] ?? 0);
    $province    = trim($body['province'] ?? '');
    $county      = trim($body['county'] ?? '') ?: null;
    $district    = trim($body['district'] ?? '') ?: null;
    if (!$target_user) json_error('کاربر مقصد مشخص نیست');
    if ($province === '') json_error('استان الزامی است');
    $stmt = db()->prepare("SELECT id, role, company_id FROM users WHERE id = ?");
    $stmt->execute([$target_user]);
    $tu = $stmt->fetch();
    if (!$tu) json_error('کاربر مقصد یافت نشد', 404);
    if ($user['role'] !== 'superadmin' && $tu['company_id'] != $user['cid']) {
        json_error('این کاربر در شرکت شما نیست', 403);
    }
    if ($user['role'] === 'marketing') {
        if ($tu['role'] !== 'visitor') json_error('سرپرست فروش فقط می‌تواند به ویزیتور منطقه دهد', 403);
        // سرپرستی که کل کشور را پوشش می‌دهد، محدودیت منطقه‌ای ندارد
        $q = db()->prepare("SELECT all_provinces FROM users WHERE id = ? LIMIT 1");
        $q->execute([$user['uid']]);
        $allProv = (int) $q->fetchColumn() === 1;

        if (!$allProv) {
            $stmt = db()->prepare("SELECT province, county, district FROM user_regions WHERE user_id = ?");
            $stmt->execute([$user['uid']]);
            $owned = $stmt->fetchAll();
            if (!$owned || !region_within($owned, $province, $county, $district)) {
                json_error('این منطقه خارج از محدوده‌ی شماست', 403);
            }
        }
    } else {
        if (!in_array($tu['role'], ['marketing'])) json_error('مدیرکل فقط به سرپرست فروش منطقه می‌دهد', 403);
    }
    $stmt = db()->prepare("SELECT id FROM user_regions WHERE user_id=? AND province=? AND IFNULL(county,'')=IFNULL(?,'') AND IFNULL(district,'')=IFNULL(?,'')");
    $stmt->execute([$target_user, $province, $county, $district]);
    if ($stmt->fetch()) json_error('این منطقه قبلاً تخصیص داده شده است');
    db()->prepare("INSERT INTO user_regions (user_id, company_id, province, county, district, assigned_by) VALUES (?,?,?,?,?,?)")
        ->execute([$target_user, $tu['company_id'], $province, $county, $district, $user['uid']]);
    json_success(['id' => db()->lastInsertId()], 'منطقه تخصیص داده شد');
}

if ($method === 'DELETE' && $id) {
    $user = require_role('superadmin','manager','marketing');
    $stmt = db()->prepare("SELECT ur.*, u.role as target_role FROM user_regions ur JOIN users u ON u.id=ur.user_id WHERE ur.id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) json_error('تخصیص یافت نشد', 404);
    if ($user['role'] !== 'superadmin' && $row['company_id'] != $user['cid']) json_error('دسترسی غیرمجاز', 403);
    if ($user['role'] === 'marketing' && $row['target_role'] !== 'visitor') json_error('شما فقط می‌توانید منطقه‌ی ویزیتورها را حذف کنید', 403);
    db()->prepare("DELETE FROM user_regions WHERE id = ?")->execute([$id]);
    json_success([], 'تخصیص حذف شد');
}


/* ===== KCRM PATCH: regions/tree ===== */
if ($method === 'GET' && $id === 'tree') {
    $user = require_role('superadmin', 'manager');
    $cid  = $user['cid'] ?? ($_GET['company_id'] ?? null);
    $sql = "SELECT DISTINCT ur.province, ur.county, ur.district FROM user_regions ur JOIN users u ON u.id = ur.user_id WHERE u.role='visitor' AND u.status='active' AND ur.province IS NOT NULL AND ur.province <> ''";
    $params = [];
    if ($cid) { $sql .= " AND u.company_id = ?"; $params[] = $cid; }
    $sql .= " ORDER BY ur.province, ur.county, ur.district";
    $st = db()->prepare($sql); $st->execute($params); $rows = $st->fetchAll();
    $tree = [];
    foreach ($rows as $r) {
        $p=$r['province'];
        if (!isset($tree[$p])) $tree[$p]=['whole'=>false,'counties'=>[]];
        if ($r['county']===null || $r['county']==='') { $tree[$p]['whole']=true; continue; }
        $c=$r['county'];
        if (!isset($tree[$p]['counties'][$c])) $tree[$p]['counties'][$c]=['whole'=>false,'districts'=>[]];
        if ($r['district']===null || $r['district']==='') $tree[$p]['counties'][$c]['whole']=true;
        else $tree[$p]['counties'][$c]['districts'][$r['district']]=true;
    }
    $provinces=[];
    foreach ($tree as $pName=>$pv){
        $counties=[];
        foreach ($pv['counties'] as $cName=>$co) $counties[]=['name'=>$cName,'whole'=>$co['whole'],'districts'=>array_keys($co['districts'])];
        $provinces[]=['name'=>$pName,'whole'=>$pv['whole'],'counties'=>$counties];
    }
    json_success(['provinces'=>$provinces]);
}
json_error('مسیر یافت نشد', 404);
