<?php
if ($method === 'GET' && !$id) {
    $user = require_role('superadmin','manager','supervisor','visitor','marketing','warehouse');
    $where = $user['role'] !== 'superadmin' ? 'WHERE c.company_id = ? AND c.status=\'active\'' : 'WHERE c.status=\'active\'';
    $params = $user['role'] !== 'superadmin' ? [$user['cid']] : [];
    $stmt = db()->prepare("
        SELECT c.*, COUNT(p.id) as product_count
        FROM product_categories c
        LEFT JOIN products p ON p.category_id = c.id AND p.status='active'
        $where
        GROUP BY c.id
        ORDER BY c.parent_id ASC, c.sort_order ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Build tree without references
    $flat = [];
    foreach ($rows as $row) {
        $flat[$row['id']] = $row;
        $flat[$row['id']]['children'] = [];
    }
    $tree = [];
    foreach ($flat as $rid => $row) {
        if ($row['parent_id'] && isset($flat[$row['parent_id']])) {
            $flat[$row['parent_id']]['children'][] = $flat[$rid];
        } else {
            $tree[] = $flat[$rid];
        }
    }
    // Re-attach children
    foreach ($tree as &$parent) {
        $parent['children'] = [];
        foreach ($flat as $row) {
            if ($row['parent_id'] == $parent['id']) {
                $parent['children'][] = $row;
            }
        }
    }
    json_success(['categories'=>$tree,'flat'=>array_values($flat)]);
}

if ($method === 'GET' && $id) {
    $user = require_role('superadmin','manager','supervisor','visitor','marketing','warehouse');
    $stmt = db()->prepare("SELECT * FROM product_categories WHERE id=?");
    $stmt->execute([$id]);
    $cat = $stmt->fetch();
    if (!$cat) json_error('دسته‌بندی یافت نشد',404);
    json_success(['category'=>$cat]);
}

if ($method === 'POST' && !$id) {
    $user = require_role('manager','superadmin','marketing');
    $body = get_body();
    if (empty($body['name'])) json_error('نام دسته الزامی است');
    db()->prepare("INSERT INTO product_categories (company_id,parent_id,name,icon,sort_order) VALUES (?,?,?,?,?)")
        ->execute([$user['cid'],$body['parent_id']??null,$body['name'],$body['icon']??'📦',(int)($body['sort_order']??0)]);
    json_success(['id'=>db()->lastInsertId()],'دسته‌بندی اضافه شد');
}

if ($method === 'PUT' && $id) {
    $user = require_role('manager','superadmin','marketing');
    $body = get_body();
    $updates=[];$params=[];
    foreach(['name','icon','parent_id','sort_order','status'] as $f){
        if(isset($body[$f])){$updates[]="$f=?";$params[]=$body[$f];}
    }
    if(empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');
    $params[]=$id;
    db()->prepare("UPDATE product_categories SET ".implode(',',$updates)." WHERE id=?")->execute($params);
    json_success([],'دسته‌بندی بروزرسانی شد');
}

if ($method === 'DELETE' && $id) {
    $user = require_role('manager','superadmin','marketing');
    $stmt = db()->prepare("SELECT COUNT(*) FROM products WHERE category_id=?");
    $stmt->execute([$id]);
    if($stmt->fetchColumn()>0) json_error('این دسته دارای محصول است');
    db()->prepare("DELETE FROM product_categories WHERE id=? OR parent_id=?")->execute([$id,$id]);
    json_success([],'دسته‌بندی حذف شد');
}

json_error('مسیر یافت نشد',404);
