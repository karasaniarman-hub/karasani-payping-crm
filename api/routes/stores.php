<?php
// postal-optional-v1 — کد پستی در is_complete لحاظ نمی‌شود
if ($method === 'GET' && !$id) {
    $user=$r=require_role('superadmin','manager','supervisor','visitor','marketing');
    $where=[];$params=[];
    if($user['role']!=='superadmin'){$where[]='s.company_id=?';$params[]=$user['cid'];}
    if(!empty($_GET['search'])){$where[]='(s.name LIKE ? OR s.owner_name LIKE ?)';$params[]='%'.$_GET['search'].'%';$params[]='%'.$_GET['search'].'%';}
    if(!empty($_GET['status'])){$where[]='s.status=?';$params[]=$_GET['status'];}
    if(!empty($_GET['incomplete'])){$where[]='s.is_complete=0';}
    $rf=region_filter($user,'s');
    $w=$where?'WHERE '.implode(' AND ',$where):'';
    if($rf['sql']){ $w = $w ? $w.$rf['sql'] : 'WHERE 1=1'.$rf['sql']; $params=array_merge($params,$rf['params']); }

    // ═══ store-owner-v1 ═══
    // ویزیتور فقط فروشگاه‌های خودش را می‌بیند، به‌علاوهٔ
    // فروشگاه‌های بی‌مالک. بی‌مالک‌ها حالت گذارند تا سرپرست
    // فروش با بستهٔ انتقال تخصیصشان دهد؛ اگر پنهانشان می‌کردیم
    // کار ویزیتورها تا آن موقع متوقف می‌شد.
    //
    // شناسه از توکن می‌آید، نه از پارامتر درخواست.
    if (($user['role'] ?? '') === 'visitor') {
        $own = " AND (s.visitor_id = ? OR s.visitor_id IS NULL)";
        $w = $w ? $w . $own : 'WHERE 1=1' . $own;
        $params[] = (int)($user['uid'] ?? 0);
    }
    // store-owner-v1 — نام ویزیتور برای ستون مالک در پنل
    $stmt=db()->prepare("SELECT s.*,COUNT(DISTINCT v.id) as total_visits,COUNT(DISTINCT o.id) as total_orders,COALESCE(SUM(o.final_amount),0) as total_revenue,MAX(v.created_at) as last_visit_date,vu.full_name as visitor_name FROM stores s LEFT JOIN visits v ON v.store_id=s.id LEFT JOIN orders o ON o.store_id=s.id AND o.status!='cancelled' LEFT JOIN users vu ON vu.id=s.visitor_id AND vu.company_id=s.company_id $w GROUP BY s.id ORDER BY s.name ASC");
    $stmt->execute($params);
    json_success(['stores'=>$stmt->fetchAll()]);
}

if ($method === 'GET' && $id) {
    $user=require_role('superadmin','manager','supervisor','visitor','marketing');
    tenant_require('stores', $id, 'فروشگاه یافت نشد');   // tenant-guard-v1
    $stmt=db()->prepare("SELECT s.*,COUNT(DISTINCT v.id) as total_visits,COUNT(DISTINCT o.id) as total_orders,COALESCE(SUM(o.final_amount),0) as total_revenue FROM stores s LEFT JOIN visits v ON v.store_id=s.id LEFT JOIN orders o ON o.store_id=s.id AND o.status!='cancelled' WHERE s.id=? GROUP BY s.id");
    $stmt->execute([$id]);
    $store=$stmt->fetch();
    if(!$store) json_error('فروشگاه یافت نشد',404);
    $stmt2=db()->prepare("SELECT v.*,u.full_name as visitor_name FROM visits v LEFT JOIN users u ON u.id=v.user_id WHERE v.store_id=? ORDER BY v.created_at DESC LIMIT 5");
    $stmt2->execute([$id]);
    $store['recent_visits']=$stmt2->fetchAll();
    $stmt3=db()->prepare("SELECT o.*,u.full_name as visitor_name FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.store_id=? AND o.status!='cancelled' ORDER BY o.created_at DESC LIMIT 5");
    $stmt3->execute([$id]);
    $store['recent_orders']=$stmt3->fetchAll();
    json_success(['store'=>$store]);
}

// ═══ store-transfer-v1 ═══
// انتقال مالکیت فروشگاه بین ویزیتورها.
//   store_ids        چند فروشگاه مشخص
//   from_visitor_id  همهٔ فروشگاه‌های یک ویزیتور
//   to_visitor_id    مقصد؛ صفر یعنی بی‌مالک کردن
//
// هر دو کوئری قید company_id از توکن دارند، پس شناسهٔ فروشگاه
// یا ویزیتورِ شرکت دیگر هیچ اثری ندارد.
if ($method === 'POST' && $id === 'transfer') {
    $user = require_role('manager', 'supervisor', 'superadmin', 'marketing');
    $b    = get_body();
    $cid  = (int)($user['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $to = (int)($b['to_visitor_id'] ?? 0);
    if ($to > 0) {
        $q = db()->prepare("SELECT id FROM users
                            WHERE id = ? AND company_id = ?
                              AND role = 'visitor' AND status = 'active' LIMIT 1");
        $q->execute([$to, $cid]);
        // «یافت نشد» عمدی است تا وجود کاربر شرکت دیگر لو نرود
        if (!$q->fetch()) json_error('ویزیتور مقصد یافت نشد', 404);
    }

    $from = (int)($b['from_visitor_id'] ?? 0);
    $ids  = is_array($b['store_ids'] ?? null)
          ? array_values(array_filter(array_map('intval', $b['store_ids'])))
          : [];

    if ($from > 0) {
        $st = db()->prepare("UPDATE stores SET visitor_id = ?
                             WHERE company_id = ? AND visitor_id = ?");
        $st->execute([$to ?: null, $cid, $from]);
        $n = $st->rowCount();
    } elseif ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = db()->prepare("UPDATE stores SET visitor_id = ?
                             WHERE company_id = ? AND id IN ($ph)");
        $st->execute(array_merge([$to ?: null, $cid], $ids));
        $n = $st->rowCount();
    } else {
        json_error('فروشگاه یا ویزیتور مبدأ را مشخص کنید');
    }

    json_success(['moved' => $n], $n . ' فروشگاه منتقل شد');
}


if ($method === 'POST' && !$id) {
    $user=require_role('manager','supervisor','superadmin','visitor','marketing');
    $body=get_body();
    if(empty($body['name'])) json_error('نام فروشگاه الزامی است');
    $is_complete=(!empty($body['name'])&&!empty($body['buyer_name'])&&!empty($body['buyer_phone'])&&!empty($body['address'])&&!empty($body['lat'])&&!empty($body['lng']))?1:0;
    db()->prepare("INSERT INTO stores (company_id,name,owner_name,buyer_name,buyer_phone,phone,address,postal_code,area,province,city,county,district,lat,lng,store_image,status,notes,is_complete) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([
            $user['cid'],
            $body['name'],
            $body['owner_name']  ?? null,
            $body['buyer_name']  ?? null,
            $body['buyer_phone'] ?? null,
            $body['phone']       ?? null,
            $body['address']     ?? null,
            $body['postal_code'] ?? null,
            $body['area']        ?? null,
            $body['province']    ?? null,
            $body['city']        ?? null,
            $body['county']      ?? null,
            $body['district']    ?? null,
            $body['lat']         ?? null,
            $body['lng']         ?? null,
            $body['store_image'] ?? null,
            $body['status']      ?? 'active',
            $body['notes']       ?? null,
            $is_complete,
        ]);
    $newStoreId = (int)db()->lastInsertId();

    // ═══ store-owner-v1 ═══
    // مالک از توکن ثبت می‌شود، نه از بدنهٔ درخواست — تا ویزیتور
    // نتواند فروشگاه را به نام کس دیگری بزند.
    // جدا از INSERT نگه داشته شده تا فهرست ستون‌های آن دست نخورد.
    if (($user['role'] ?? '') === 'visitor' && $newStoreId > 0) {
        db()->prepare("UPDATE stores SET visitor_id = ?
                       WHERE id = ? AND company_id = ?")
            ->execute([(int)$user['uid'], $newStoreId, (int)$user['cid']]);
    }

    json_success(['id'=>$newStoreId,'is_complete'=>$is_complete],'فروشگاه با موفقیت اضافه شد');
}

if ($method === 'PUT' && $id) {
    $user=require_role('manager','supervisor','superadmin','visitor','marketing');
    $body=get_body();
    $updates=[];$params=[];
    $fields=['name','owner_name','buyer_name','buyer_phone','phone','address','postal_code','area','province','city','county','district','lat','lng','store_image','status','notes'];
    foreach($fields as $f){if(isset($body[$f])){$updates[]="$f=?";$params[]=$body[$f];}}
    $current = tenant_require('stores', $id, 'فروشگاه یافت نشد');   // tenant-guard-v1
    $is_complete=0;
    if($current){
        $merged=array_merge($current,array_filter($body,fn($v)=>$v!==null));
        $is_complete=(!empty($merged['name'])&&!empty($merged['buyer_name'])&&!empty($merged['buyer_phone'])&&!empty($merged['address'])&&!empty($merged['lat'])&&!empty($merged['lng']))?1:0;
        $updates[]='is_complete=?';$params[]=$is_complete;
    }
    if(empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');
    $params[]=$id;
    db()->prepare("UPDATE stores SET ".implode(', ',$updates)." WHERE id=?")->execute($params);
    json_success(['is_complete'=>$is_complete],'فروشگاه بروزرسانی شد');
}

if ($method === 'DELETE' && $id) {
    $user=require_role('manager','superadmin','marketing');
    db()->prepare("UPDATE stores SET status='inactive' WHERE id=?")->execute([$id]);
    json_success([],'فروشگاه غیرفعال شد');
}

if ($method === 'POST' && $id && isset($parts[2]) && $parts[2]==='image') {
    $user=require_role('visitor','supervisor','manager','superadmin','marketing');
    $body=get_body();
    if(empty($body['image'])) json_error('تصویر الزامی است');
    $imageData=$body['image'];
    if(strpos($imageData,'base64,')!==false) $imageData=substr($imageData,strpos($imageData,'base64,')+7);
    $decoded=base64_decode($imageData);
    if(!$decoded) json_error('تصویر نامعتبر است');

    // ═══ tenant-gap-v1 ═══
    // مسیرهای همسایه tenant_require دارند، این یکی جا افتاده بود:
    // ویزیتور یک شرکت می‌توانست تصویر فروشگاه شرکت دیگر را بازنویسی
    // کند. بررسی پیش از نوشتن فایل انجام می‌شود تا فایل یتیم هم
    // روی دیسک نماند.
    $__sc = db()->prepare("SELECT company_id FROM stores WHERE id = ? LIMIT 1");
    $__sc->execute([$id]);
    $__scid = (int)$__sc->fetchColumn();
    if (!$__scid) json_error('فروشگاه یافت نشد', 404);
    if ($user['role'] !== 'superadmin' && $__scid !== (int)($user['cid'] ?? 0))
        json_error('فروشگاه یافت نشد', 404);

    $dir='/var/www/karasanicrm/public/uploads/stores/';
    if(!is_dir($dir)) mkdir($dir,0755,true);
    $filename='store_'.$id.'_'.time().'.jpg';
    file_put_contents($dir.$filename,$decoded);
    $imageUrl='/uploads/stores/'.$filename;
    db()->prepare("UPDATE stores SET store_image=? WHERE id=? AND company_id=?")
        ->execute([$imageUrl,$id,$__scid]);
    json_success(['image_url'=>$imageUrl],'تصویر آپلود شد');
}

json_error('مسیر یافت نشد',404);
