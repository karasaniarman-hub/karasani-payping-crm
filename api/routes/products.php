<?php
// Special routes first

// ═══════════════════════════════════════════════════════════
//  stock-authority-v1 — موجودی فقط از انبار
//  · ثبت محصول: موجودی همیشه ۰ (مگر «بدون کنترل موجودی» توسط مدیرکل)
//  · ویرایش محصول: stock و reduce_stock دیگر پذیرفته نمی‌شوند
//  · مرجع موجودی: wh_stock → wh_sync_product() → products.stock
// ═══════════════════════════════════════════════════════════

/**
 * محصول را با قید شرکت برمی‌گرداند — جلوگیری از نشت بین مستاجرها.
 * superadmin استثناست. اگر پیدا نشود، ۴۰۴ می‌دهد و اجرا را قطع می‌کند.
 */
if (!function_exists('prod_require')) {
    function prod_require(array $user, $pid): array {
        $pid = (int)$pid;
        if ($pid <= 0) json_error('محصول یافت نشد', 404);
        if (($user['role'] ?? '') === 'superadmin') {
            $st = db()->prepare("SELECT * FROM products WHERE id=? LIMIT 1");
            $st->execute([$pid]);
        } else {
            $st = db()->prepare("SELECT * FROM products WHERE id=? AND company_id=? LIMIT 1");
            $st->execute([$pid, (int)$user['cid']]);
        }
        $row = $st->fetch();
        if (!$row) json_error('محصول یافت نشد', 404);
        return $row;
    }
}

/** آیا این نقش اجازهٔ تعیین «بدون کنترل موجودی» دارد؟ */
if (!function_exists('prod_can_untracked')) {
    function prod_can_untracked(array $user): bool {
        // stock-authority-v5 — عملیات کاتالوگ در پنل سرپرست فروش انجام می‌شود؛
        // مدیرکل دید نظارتی دارد و اصلاً صفحهٔ محصولات را در منو ندارد.
        return in_array($user['role'] ?? '', ['marketing', 'manager', 'superadmin'], true);
    }
}

// ═══════════════════════════════════════════════════════════
//  تخفیف گروهی — discount-v1
// ═══════════════════════════════════════════════════════════

// ───────── POST /api/products/discount ─────────
// body: { ids:[], percent, from, to }   |   { ids:[], remove:true }
if ($method === 'POST' && $id === 'discount') {
    $user = require_role('manager', 'superadmin', 'marketing');
    $cid  = $user['role'] === 'superadmin' ? (int)($_GET['company_id'] ?? 0) : (int)$user['cid'];
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $ids = (isset($b['ids']) && is_array($b['ids'])) ? array_values(array_unique(array_map('intval', $b['ids']))) : [];
    $ids = array_filter($ids, fn($x) => $x > 0);
    if (!$ids) json_error('محصولی انتخاب نشده است');
    if (count($ids) > 500) json_error('حداکثر ۵۰۰ محصول در هر بار');

    $ph = implode(',', array_fill(0, count($ids), '?'));

    // ── حذف تخفیف ──
    if (!empty($b['remove'])) {
        $st = db()->prepare("UPDATE products
                             SET discount_percent = 0, discount_from = NULL, discount_to = NULL
                             WHERE company_id = ? AND id IN ($ph)");
        $st->execute(array_merge([$cid], $ids));
        json_success(['affected' => $st->rowCount()], 'تخفیف حذف شد');
    }

    // ── اعمال تخفیف ──
    $pct = (float)($b['percent'] ?? 0);
    if ($pct <= 0 || $pct > 90) json_error('درصد تخفیف باید بین ۱ تا ۹۰ باشد');

    $from = trim((string)($b['from'] ?? ''));
    $to   = trim((string)($b['to']   ?? ''));

    $fromSql = $from !== '' ? (date('Y-m-d H:i:s', strtotime($from . ' 00:00:00')) ?: null) : null;
    $toSql   = $to   !== '' ? (date('Y-m-d H:i:s', strtotime($to   . ' 23:59:59')) ?: null) : null;

    if ($fromSql && $toSql && strtotime($toSql) < strtotime($fromSql)) {
        json_error('تاریخ پایان نمی‌تواند پیش از تاریخ شروع باشد');
    }

    $st = db()->prepare("UPDATE products
                         SET discount_percent = ?, discount_from = ?, discount_to = ?
                         WHERE company_id = ? AND id IN ($ph)");
    $st->execute(array_merge([$pct, $fromSql, $toSql, $cid], $ids));

    json_success([
        'affected' => $st->rowCount(),
        'percent'  => $pct,
        'from'     => $fromSql,
        'to'       => $toSql,
    ], 'تخفیف اعمال شد');
}


if ($method === 'GET' && $id === 'limit') {
    $user = require_role('manager','superadmin','supervisor','marketing','warehouse');
    if ($user['role'] === 'superadmin') {
        json_success(['free_limit'=>10,'current'=>0,'limit'=>9999,'can_add'=>true,'remaining'=>9999,'pack_size'=>10,'pack_price'=>50000]);
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM products WHERE company_id=? AND status='active'");
    $stmt->execute([$user['cid']]);
    $current=(int)$stmt->fetchColumn();
    $stmt2=db()->prepare("SELECT product_limit FROM companies WHERE id=?");
    $stmt2->execute([$user['cid']]);
    $co=$stmt2->fetch();
    $limit=(int)($co['product_limit']??10);
    $pr=db()->query("SELECT * FROM product_pricing LIMIT 1")->fetch();
    json_success([
        'current'    => $current,
        'limit'      => $limit,
        'free_limit' => (int)($pr['free_limit']??10),
        'pack_size'  => (int)($pr['pack_size']??10),
        'pack_price' => (int)($pr['pack_price']??50000),
        'can_add'    => $current < $limit,
        'remaining'  => max(0,$limit-$current),
    ]);
}

if ($method === 'POST' && $id === 'buy-pack') {
    $user=require_role('manager','superadmin','marketing');
    // ═══ close-free-cap-v1 — این مسیر بسته شد ═══
    // ظرفیت فقط پس از پرداخت واقعی افزوده می‌شود.
    // مسیر معتبر: POST /api/payment/buy  با body: {kind:'capacity', fkey, packs}
    json_error('این روش خرید دیگر فعال نیست. لطفاً صفحه را تازه کنید و دوباره تلاش کنید.', 410);
    $body=get_body();
    $packs=max(1,(int)($body['packs']??1));
    $pr=db()->query("SELECT * FROM product_pricing LIMIT 1")->fetch();
    $ps=(int)($pr['pack_size']??10);
    $pp=(int)($pr['pack_price']??50000);
    $stmt=db()->prepare("SELECT product_limit FROM companies WHERE id=?");
    $stmt->execute([$user['cid']]);
    $co=$stmt->fetch();
    $nl=(int)($co['product_limit']??10)+($packs*$ps);
    $pdo=db();$pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE companies SET product_limit=? WHERE id=?")->execute([$nl,$user['cid']]);
        $pdo->prepare("INSERT INTO product_purchases(company_id,pack_size,amount_paid,new_limit)VALUES(?,?,?,?)")->execute([$user['cid'],$packs*$ps,$packs*$pp,$nl]);
        $pdo->commit();
        json_success(['new_limit'=>$nl,'packs'=>$packs,'pack_size'=>$ps,'total_paid'=>$packs*$pp],$packs.' بسته خریداری شد');
    } catch(Exception $e){$pdo->rollBack();json_error('خطا: '.$e->getMessage(),500);}
}

// POST /api/products/{id}/image
if ($method === 'POST' && $id && isset($parts[2]) && $parts[2]==='image') {
    $user=require_role('manager','superadmin','marketing');
    $prod=prod_require($user,$id);            // stock-authority-v1 — قید شرکت
    $body=get_body();
    if(empty($body['image'])) json_error('تصویر الزامی است');
    $imageData=$body['image'];
    if(strpos($imageData,'base64,')!==false) $imageData=substr($imageData,strpos($imageData,'base64,')+7);
    $decoded=base64_decode($imageData);
    if(!$decoded) json_error('تصویر نامعتبر است');
    $dir='/var/www/karasanicrm/public/uploads/products/';
    if(!is_dir($dir)) mkdir($dir,0755,true);
    $filename='product_'.(int)$prod['id'].'_'.time().'.jpg';
    file_put_contents($dir.$filename,$decoded);
    $imageUrl='/uploads/products/'.$filename;
    db()->prepare("UPDATE products SET image_url=? WHERE id=?")->execute([$imageUrl,(int)$prod['id']]);
    json_success(['image_url'=>$imageUrl],'تصویر آپلود شد');
}

// GET /api/products
if ($method === 'GET' && !$id) {
    $user=require_role('superadmin','manager','supervisor','visitor','marketing','warehouse');
    $where=[];$params=[];
    if($user['role']!=='superadmin'){$where[]='p.company_id=?';$params[]=$user['cid'];}
    // ═══ product-archive-v1 ═══
    // بایگانی‌ها پیش‌فرض نمایش داده نمی‌شوند. برای دیدنشان باید
    // صریح status=archived فرستاده شود.
    if(!empty($_GET['status'])){$where[]='p.status=?';$params[]=$_GET['status'];}
    else{$where[]="p.status <> 'archived'";}
    if(!empty($_GET['category_id'])){$where[]='p.category_id=?';$params[]=$_GET['category_id'];}
    if(!empty($_GET['search'])){$where[]='(p.name LIKE ? OR p.sku LIKE ?)';$params[]='%'.$_GET['search'].'%';$params[]='%'.$_GET['search'].'%';}
    $w=$where?'WHERE '.implode(' AND ',$where):'';

    // stock-authority-v2 — دامنهٔ منطقه‌ای انباردار (بقیهٔ نقش‌ها بی‌اثر)
    $scope = function_exists('product_scope_filter')
           ? product_scope_filter($user, 'p') : ['sql'=>'','params'=>[]];
    if ($scope['sql'] !== '') {
        $w = $w === '' ? 'WHERE 1=1' . $scope['sql'] : $w . $scope['sql'];
        $params = array_merge($params, $scope['params']);
    }

    $stmt=db()->prepare("
        SELECT p.*,
               c.name as category_name, c.icon as category_icon,
               c.parent_id as parent_category_id,          -- cat-filter-v1
               cp.name as parent_category_name
        FROM products p
        LEFT JOIN product_categories c ON c.id=p.category_id
        LEFT JOIN product_categories cp ON cp.id=c.parent_id
        $w
        ORDER BY c.sort_order ASC, p.name ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    // ═══ discount-v1 — قیمت نهایی و وضعیت تخفیف ═══
    foreach ($rows as &$_p) {
        $_p['discount_active'] = product_discount_active($_p);
        $_p['final_price']     = product_price_now($_p);
    }
    unset($_p);
    json_success(['products'=>$rows]);
}

// GET /api/products/{id}
if ($method === 'GET' && $id) {
    // stock-authority-v2 — انباردار برای ویرایش فیلدهای انبارداری لازمش دارد.
    // عمداً فیلتر منطقه‌ای اینجا اعمال نمی‌شود: اگر کالایی در انبار یا سفارش
    // انباردار باشد، باید همیشه بتواند اطلاعاتش را بخواند. قید شرکت برقرار است.
    $user=require_role('superadmin','manager','supervisor','visitor','marketing','warehouse');
    prod_require($user,$id);                  // stock-authority-v1 — قید شرکت
    $stmt=db()->prepare("
        SELECT p.*,
               c.name as category_name, c.icon as category_icon,
               c.parent_id as parent_category_id,          -- cat-filter-v1
               cp.name as parent_category_name
        FROM products p
        LEFT JOIN product_categories c ON c.id=p.category_id
        LEFT JOIN product_categories cp ON cp.id=c.parent_id
        WHERE p.id=?
    ");
    $stmt->execute([(int)$id]);
    $p=$stmt->fetch();
    if(!$p) json_error('محصول یافت نشد',404);
    $p['discount_active'] = product_discount_active($p);
    $p['final_price']     = product_price_now($p);
    json_success(['product'=>$p]);
}

// POST /api/products
if ($method === 'POST' && !$id) {
    $user=require_role('manager','superadmin','marketing');
    $body=get_body();
    if(empty($body['name']))  json_error('نام محصول الزامی است');
    if(empty($body['price'])) json_error('قیمت محصول الزامی است');

    // Check limit
    if($user['role']!=='superadmin'){
        $stmt=db()->prepare("SELECT COUNT(*) FROM products WHERE company_id=? AND status='active'");
        $stmt->execute([$user['cid']]);
        $current=(int)$stmt->fetchColumn();
        $stmt2=db()->prepare("SELECT product_limit FROM companies WHERE id=?");
        $stmt2->execute([$user['cid']]);
        $co=$stmt2->fetch();
        $limit=(int)($co['product_limit']??10);
        if($current>=$limit) json_error('به سقف محصولات رسیده‌اید ('.$current.'/'.$limit.'). بسته محصول خریداری کنید.',402);
    }

    // Auto-generate SKU if not provided
    if(empty($body['sku'])){
        $stmt=db()->prepare("SELECT COUNT(*)+1 as next FROM products WHERE company_id=?");
        $stmt->execute([$user['cid']]);
        $next=$stmt->fetchColumn();
        $body['sku']='PRD-'.str_pad($next,4,'0',STR_PAD_LEFT);
    }

    // ═══ stock-authority-v1 ═══
    // موجودی هنگام تعریف محصول همیشه صفر است. مقدار ارسالی از فرم نادیده
    // گرفته می‌شود؛ تعداد را فقط انباردار با سند انبار ثبت می‌کند.
    // استثنا: «کالای بدون کنترل موجودی» (-1) که فقط مدیرکل می‌تواند بزند.
    $stockInit = 0;
    if (!empty($body['unlimited']) && prod_can_untracked($user)) $stockInit = -1;

    // cost-price-v1 — بهای خرید برای محاسبهٔ سود لازم است
    db()->prepare("INSERT INTO products (company_id,category_id,name,sku,price,consumer_price,cost_price,commission_percent,unit,stock,min_order,max_order,order_step,description,image_url,status,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([
            $user['cid'],
            $body['category_id']    ?? null,
            $body['name'],
            $body['sku'],
            (int)$body['price'],
            (int)($body['consumer_price'] ?? 0),
            max(0, (int)($body['cost_price'] ?? 0)),
            (float)($body['commission_percent'] ?? 0),
            $body['unit']           ?? 'عدد',
            $stockInit,
            (int)($body['min_order']?? 1),
            (int)($body['max_order']?? 0),
            (int)($body['order_step']??1),
            $body['description']    ?? null,
            $body['image_url']      ?? null,
            $body['status']         ?? 'active',
            (int)($user['uid'] ?? 0) ?: null,
        ]);
    $newId = db()->lastInsertId();

    // ═══ product-zero-sale-v1 ═══
    // جدا از INSERT نگه داشته شده تا فهرست ستون‌های آن دست نخورد.
    // قید شرکت صریح است، هرچند شناسه تازه ساخته شده — تکیه بر
    // تأیید غیرمستقیم شکننده است.
    if (!empty($body['allow_zero_sale']) && prod_can_untracked($user)) {
        db()->prepare("UPDATE products SET allow_zero_sale = 1
                       WHERE id = ? AND company_id = ?")
            ->execute([(int)$newId, (int)$user['cid']]);
    }
    json_success(['id'=>$newId,'sku'=>$body['sku'],'stock'=>$stockInit],'محصول اضافه شد — ثبت موجودی با انبار است');
}

// PUT /api/products/{id}
if ($method === 'PUT' && $id) {
    $user=require_role('manager','superadmin','marketing');
    $prod=prod_require($user,$id);            // stock-authority-v1 — قید شرکت
    $body=get_body();
    $updates=[];$params=[];
    // ═══ stock-authority-v1 ═══
    // 'stock' و 'reduce_stock' عمداً از این فهرست حذف شده‌اند.
    // موجودی فقط از طریق اسناد انبار (wh_apply_doc → wh_sync_product) تغییر می‌کند.
    // cost-price-v1 — cost_price به فیلدهای قابل ویرایش اضافه شد
    $fields=['name','sku','category_id','price','consumer_price','cost_price','commission_percent','unit','min_order','max_order','order_step','description','image_url','status'];
    foreach($fields as $f){
        if(isset($body[$f])){
            $updates[]="$f=?";
            $params[]=in_array($f,['price','consumer_price','cost_price','min_order','max_order','order_step'])?max(0,(int)$body[$f]):($f==='commission_percent'?(float)$body[$f]:$body[$f]);
        }
    }

    // ═══ product-zero-sale-v1 ═══
    // همان دروازهٔ دسترسی «بدون کنترل موجودی». اگر نقش مجاز نباشد
    // فیلد بی‌صدا نادیده گرفته می‌شود، نه اینکه خطا بدهد — رفتار
    // یکسان با فیلد همسایه.
    if (array_key_exists('allow_zero_sale', $body) && prod_can_untracked($user)) {
        $updates[] = 'allow_zero_sale=?';
        $params[]  = !empty($body['allow_zero_sale']) ? 1 : 0;
    }

    // تغییر حالت «بدون کنترل موجودی» — فقط مدیرکل
    if (array_key_exists('unlimited', $body) && prod_can_untracked($user)) {
        if (!empty($body['unlimited'])) {
            $updates[]='stock=?'; $params[]=-1;
        } elseif ((int)$prod['stock'] === -1) {
            // بازگشت به حالت کنترل‌شده: مقدار واقعی انبار جایگزین شود، نه صفر
            $q=db()->prepare("SELECT COALESCE(SUM(qty),0) FROM wh_stock WHERE company_id=? AND product_id=?");
            $q->execute([(int)$prod['company_id'], (int)$prod['id']]);
            $updates[]='stock=?'; $params[]=(int)$q->fetchColumn();
        }
    }

    if(empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');
    $params[]=(int)$prod['id'];
    db()->prepare("UPDATE products SET ".implode(',',$updates)." WHERE id=?")->execute($params);
    json_success([],'محصول بروزرسانی شد');
}

// DELETE /api/products/{id}
if ($method === 'DELETE' && $id) {
    $user=require_role('manager','superadmin','marketing');
    $prod=prod_require($user,$id);            // stock-authority-v1 — قید شرکت
    $pid = (int)$prod['id'];

    // ═══ product-archive-v1 ═══
    // محصولی که فروش یا گردش انبار داشته حذف نمی‌شود؛ فاکتورها و
    // اسناد انبار به آن ارجاع دارند و شکستنشان گزارش‌های مالی را
    // بی‌معنا می‌کند. چنین محصولی بایگانی می‌شود: از فهرست عادی
    // می‌رود ولی تاریخچه دست‌نخورده می‌ماند.
    $history = [
        ['order_items',         'product_id', 'فروش'],
        ['wh_moves',            'product_id', 'گردش انبار'],
        ['wh_doc_items',        'product_id', 'سند انبار'],
        ['delivery_item_lines', 'product_id', 'تحویل'],
        ['prod_consumption',    'product_id', 'مصرف تولید'],
        ['prod_orders',         'product_id', 'سفارش تولید'],
        ['bom_items',           'product_id', 'فرمول ساخت'],
    ];
    $found = [];
    foreach ($history as $h) {
        try {
            $q = db()->prepare("SELECT COUNT(*) FROM `{$h[0]}` WHERE `{$h[1]}` = ?");
            $q->execute([$pid]);
            $n = (int)$q->fetchColumn();
            if ($n > 0) $found[] = $h[2] . ': ' . $n;
        } catch (Exception $e) {
            // جدول یا ستون وجود ندارد — نادیده گرفته می‌شود
        }
    }

    if ($found) {
        db()->prepare("UPDATE products SET status='archived' WHERE id=? AND company_id=?")
            ->execute([$pid, (int)$prod['company_id']]);
        json_success(['archived'=>true,'reasons'=>$found],
            'این محصول سابقه دارد (' . implode('، ', $found) .
            ') و حذف نشد. بایگانی شد تا از فهرست برود و تاریخچه بماند.');
    }

    // بدون سابقه: وضعیت جاری پاک و محصول واقعاً حذف می‌شود
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        foreach (['wh_stock','warehouse_stock','woo_product_map'] as $t) {
            try { $pdo->prepare("DELETE FROM `$t` WHERE product_id = ?")->execute([$pid]); }
            catch (Exception $e) { /* جدول نیست */ }
        }
        $pdo->prepare("DELETE FROM products WHERE id = ? AND company_id = ?")
            ->execute([$pid, (int)$prod['company_id']]);
        if ($own) $pdo->commit();
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        // اگر کلید خارجی دیگری مانع شد، بایگانی می‌کنیم — لایهٔ آخر
        error_log('PROD[del_fail] pid=' . $pid . ' ' . $e->getMessage());
        db()->prepare("UPDATE products SET status='archived' WHERE id=? AND company_id=?")
            ->execute([$pid, (int)$prod['company_id']]);
        json_success(['archived'=>true],
            'محصول به دلیل ارجاع در بخش دیگری حذف نشد و بایگانی شد.');
    }

    json_success(['deleted'=>true], 'محصول حذف شد');
}

json_error('مسیر یافت نشد',404);
