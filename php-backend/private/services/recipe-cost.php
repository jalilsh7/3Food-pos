<?php

/** Calculate the server-authoritative unit cost from the effective recipe and selected options. */
function product_unit_cost(PDO $pdo, array $product, array $selectedOptionIds = []): int {
    $configured=max(0,(int)($product['cost']??0));
    $recipe=$product['recipe']??[];
    if(($product['recipeMode']??'own')==='inherit'){
        $parentId=(string)($product['recipeParentProductId']??'');
        $parentStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? LIMIT 1");
        $parentStmt->execute([$parentId]);$parentRaw=$parentStmt->fetchColumn();
        $parent=is_string($parentRaw)?json_decode($parentRaw,true):null;
        if(is_array($parent)&&($parent['recipeMode']??'own')!=='inherit'&&is_array($parent['recipe']??null))$recipe=$parent['recipe'];
    }
    $baseCost=$configured;
    $stmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='ingredients' AND id=? LIMIT 1");
    if(is_array($recipe)&&$recipe){
        $total=0.0;
        $lineCount=0;
        foreach($recipe as $line){
            if(!is_array($line)){$total=null;break;}
            $id=trim((string)($line['ingredientId']??''));
            $qtyRaw=$line['qty']??null;
            if($id===''||!is_numeric($qtyRaw)){$total=null;break;}
            $qty=(float)$qtyRaw;
            if(!is_finite($qty)||$qty<=0||$qty>1000000){$total=null;break;}
            $stmt->execute([$id]);$raw=$stmt->fetchColumn();
            $ingredient=is_string($raw)?json_decode($raw,true):null;
            $unitCostRaw=is_array($ingredient)?($ingredient['costPerUnit']??null):null;
            if(!is_array($ingredient)||!is_numeric($unitCostRaw)){$total=null;break;}
            $unitCost=(float)$unitCostRaw;
            if(!is_finite($unitCost)||$unitCost<0){$total=null;break;}
            $total+=$unitCost*$qty;
            $lineCount++;
        }
        // Never understate base COGS with a partial recipe.
        if($total!==null&&$lineCount>0)$baseCost=(int)round($total);
    }
    $selected=array_fill_keys(array_map('strval',$selectedOptionIds),true);
    if(!$selected)return $baseCost;
    $optionCost=0.0;
    foreach(($product['options']??[]) as $option){
        if(!is_array($option)||!isset($selected[(string)($option['id']??'')]))continue;
        $ingredientId=trim((string)($option['ingredientId']??''));
        if($ingredientId==='')continue;
        $qtyRaw=$option['ingredientQty']??null;
        if(!is_numeric($qtyRaw))return $baseCost;
        $qty=(float)$qtyRaw;
        if(!is_finite($qty)||$qty<=0||$qty>1000000)return $baseCost;
        $stmt->execute([$ingredientId]);$raw=$stmt->fetchColumn();
        $ingredient=is_string($raw)?json_decode($raw,true):null;
        $unitCostRaw=is_array($ingredient)?($ingredient['costPerUnit']??null):null;
        if(!is_array($ingredient)||!is_numeric($unitCostRaw))return $baseCost;
        $unitCost=(float)$unitCostRaw;
        if(!is_finite($unitCost)||$unitCost<0)return $baseCost;
        $optionCost+=$unitCost*$qty;
    }
    return (int)round($baseCost+$optionCost);
}

/**
 * Resolve and validate the effective recipe for an order line.
 * Recipe inheritance is intentionally limited to one parent level.
 *
 * @return array{recipe: array, parent_id: ?string, parent_raw: ?string, parent: ?array}
 */
function resolve_order_product_recipe(PDO $pdo, array $product, string $productId): array {
    $recipe = $product['recipe'] ?? [];
    $parentId = null;
    $parentRaw = null;
    $parent = null;

    if (($product['recipeMode'] ?? 'own') === 'inherit') {
        $parentId = (string)($product['recipeParentProductId'] ?? '');
        if ($parentId === '' || $parentId === $productId || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $parentId)) {
            return ['ok' => false, 'error' => 'invalid_recipe_parent', 'message' => 'محصول مادر رسپی معتبر نیست'];
        }
        $parentStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? LIMIT 1");
        $parentStmt->execute([$parentId]);
        $parentRaw = $parentStmt->fetchColumn();
        $parent = is_string($parentRaw) ? json_decode($parentRaw, true) : null;
        if (!is_array($parent) || ($parent['recipeMode'] ?? 'own') === 'inherit' || !is_array($parent['recipe'] ?? null)) {
            return ['ok' => false, 'error' => 'invalid_recipe_parent', 'message' => 'رسپی محصول مادر معتبر نیست یا زنجیره ارث‌بری مجاز نیست'];
        }
        $recipe = $parent['recipe'];
    }

    if (!is_array($recipe) || count($recipe) > 100) {
        return ['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'دستور ساخت یکی از محصولات معتبر نیست'];
    }
    foreach ($recipe as $recipeLine) {
        if (!is_array($recipeLine) || !is_string($recipeLine['ingredientId'] ?? null) ||
            !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $recipeLine['ingredientId']) ||
            !is_numeric($recipeLine['qty'] ?? null)) {
            return ['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'دستور ساخت یکی از محصولات ناقص است؛ ابتدا منوی محصول را اصلاح کنید'];
        }
        $recipeQty = (float)$recipeLine['qty'];
        if (!is_finite($recipeQty) || $recipeQty <= 0 || $recipeQty > 1000000 || round($recipeQty, 3) !== $recipeQty) {
            return ['ok' => false, 'error' => 'invalid_product_recipe_quantity', 'message' => 'مقدار ماده اولیه در دستور ساخت معتبر نیست'];
        }
    }

    return ['ok' => true, 'recipe' => $recipe, 'parent_id' => $parentId, 'parent_raw' => $parentRaw, 'parent' => $parent];
}

/**
 * Add validated base-recipe consumption to an order-wide ingredient requirement map.
 *
 * @return array{ok: bool, error?: string, message?: string}
 */
function accumulate_order_recipe_ingredients(array &$ingredientNeeds, array $recipe, int $productQuantity): array {
    if ($productQuantity < 1 || $productQuantity > 999 || !is_array($recipe) || count($recipe) > 100) {
        return ['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'دستور ساخت یکی از محصولات معتبر نیست'];
    }
    foreach ($recipe as $recipeLine) {
        if (!is_array($recipeLine) || !is_string($recipeLine['ingredientId'] ?? null) ||
            !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $recipeLine['ingredientId']) ||
            !is_numeric($recipeLine['qty'] ?? null)) {
            return ['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'دستور ساخت یکی از محصولات ناقص است؛ ابتدا منوی محصول را اصلاح کنید'];
        }
        $recipeQty = (float)$recipeLine['qty'];
        if (!is_finite($recipeQty) || $recipeQty <= 0 || $recipeQty > 1000000 || round($recipeQty, 3) !== $recipeQty) {
            return ['ok' => false, 'error' => 'invalid_product_recipe_quantity', 'message' => 'مقدار ماده اولیه در دستور ساخت معتبر نیست'];
        }
        $ingredientId = $recipeLine['ingredientId'];
        $ingredientNeeds[$ingredientId] = ($ingredientNeeds[$ingredientId] ?? 0) + ($recipeQty * $productQuantity);
    }
    return ['ok' => true];
}

/**
 * Validate selected product options and aggregate their ingredient consumption.
 * Keeps option pricing/labels and legacy option ID handling shared by create/edit.
 *
 * @return array{ok: bool, error?: string, message?: string, price_delta?: int, labels?: array, option_ids?: array}
 */
function accumulate_order_option_ingredients(array &$ingredientNeeds, $productOptions, $rawOptionIds, int $productQuantity): array {
    if ($productQuantity < 1 || $productQuantity > 999 || !is_array($rawOptionIds) || count($rawOptionIds) > 30) {
        return ['ok' => false, 'error' => 'invalid_product_option'];
    }

    $validOptions = [];
    foreach ((is_array($productOptions) ? $productOptions : []) as $option) {
        if (!is_array($option) || !isset($option['id'])) continue;
        $optionPrice = filter_var($option['price'] ?? 0, FILTER_VALIDATE_INT);
        if ($optionPrice === false) continue;
        $validOption = [
            'price' => $optionPrice,
            'name' => substr((string)($option['name'] ?? ''), 0, 120),
        ];
        $optionIngredientId = trim((string)($option['ingredientId'] ?? ''));
        if ($optionIngredientId !== '') {
            $optionIngredientQty = $option['ingredientQty'] ?? null;
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $optionIngredientId) ||
                !is_numeric($optionIngredientQty) || !is_finite((float)$optionIngredientQty) ||
                (float)$optionIngredientQty <= 0 || (float)$optionIngredientQty > 1000000 ||
                round((float)$optionIngredientQty, 3) !== (float)$optionIngredientQty) {
                return ['ok' => false, 'error' => 'invalid_product_option_ingredient', 'message' => 'مصرف ماده اولیه گزینه محصول معتبر نیست'];
            }
            $validOption['ingredientId'] = $optionIngredientId;
            $validOption['ingredientQty'] = (float)$optionIngredientQty;
        }
        $validOptions[(string)$option['id']] = $validOption;
    }

    $optionIds = array_map('strval', $rawOptionIds);
    if (count($optionIds) !== count(array_unique($optionIds))) {
        return ['ok' => false, 'error' => 'duplicate_product_option'];
    }

    $priceDelta = 0;
    $optionLabels = [];
    $selectedIngredientNeeds = [];
    foreach ($optionIds as $optionId) {
        if (!array_key_exists($optionId, $validOptions)) {
            return ['ok' => false, 'error' => 'invalid_product_option'];
        }
        $selectedOption = $validOptions[$optionId];
        $priceDelta += $selectedOption['price'];
        $optionLabels[] = $selectedOption['name'];
        if (!empty($selectedOption['ingredientId'])) {
            $ingredientId = $selectedOption['ingredientId'];
            $selectedIngredientNeeds[$ingredientId] = ($selectedIngredientNeeds[$ingredientId] ?? 0) +
                ($selectedOption['ingredientQty'] * $productQuantity);
        }
    }

    foreach ($selectedIngredientNeeds as $ingredientId => $needed) {
        $ingredientNeeds[$ingredientId] = ($ingredientNeeds[$ingredientId] ?? 0) + $needed;
    }

    return [
        'ok' => true,
        'price_delta' => $priceDelta,
        'labels' => $optionLabels,
        'option_ids' => $optionIds,
    ];
}
