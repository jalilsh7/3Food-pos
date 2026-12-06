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
