<?php
// Route module loaded in the API dispatcher scope to preserve shared request context.
if ($method === 'GET' && $path === '/appearance') {
    $defaults = ['brandName'=>'صندوق فروشگاهی','primary'=>'#c2410c','secondary'=>'#1f6b4a','mode'=>'light','fontFamily'=>'custom','fontUrl'=>null,'fontName'=>null,'fontSize'=>15,'cardRadius'=>16,'buttonRadius'=>12,'logoUrl'=>null];
    $stored = $pdo->query('SELECT settings FROM app_appearance_settings WHERE id = 1')->fetchColumn();
    $settings = is_string($stored) ? json_decode($stored, true) : null;
    if (!is_array($settings)) $settings = $defaults;
    $settings = array_merge($defaults,$settings);
    // Return one canonical shape even when the database contains values written
    // by older releases (built-in font key and empty nullable upload fields).
    if (($settings['fontFamily'] ?? '') === 'byekan' || !in_array(($settings['fontFamily'] ?? ''), ['custom'], true)) {
        $settings['fontFamily'] = 'custom';
    }
    foreach (['fontUrl','fontName','logoUrl'] as $nullableField) {
        if (($settings[$nullableField] ?? null) === '') $settings[$nullableField] = null;
    }
    json_response(['ok'=>true,'settings'=>$settings]);
}
if ($method === 'POST' && $path === '/appearance') {
    $actor = require_role($pdo, ['manager']); require_csrf(); $body = request_json(); $input = $body['settings'] ?? null;
    if (!is_array($input)) json_response(['ok'=>false,'error'=>'invalid_appearance'],422);
    $brandName=trim((string)($input['brandName']??'صندوق فروشگاهی'));
    $primary=strtolower((string)($input['primary']??'')); $secondary=strtolower((string)($input['secondary']??''));
    $mode=(string)($input['mode']??''); $font=(string)($input['fontFamily']??'custom');
    // Older releases stored the built-in font as "byekan". It is now the
    // default fallback behind the custom-font option, so accept and migrate it.
    if ($font === 'byekan') $font = 'custom';
    $fontSize=filter_var($input['fontSize']??null,FILTER_VALIDATE_INT); $cardRadius=filter_var($input['cardRadius']??null,FILTER_VALIDATE_INT);
    $buttonRadius=filter_var($input['buttonRadius']??null,FILTER_VALIDATE_INT); $logoUrl=$input['logoUrl']??null; $fontUrl=$input['fontUrl']??null; $fontName=$input['fontName']??null;
    // Normalize empty values left by older forms/browsers to the canonical null.
    if ($logoUrl === '') $logoUrl = null;
    if ($fontUrl === '') $fontUrl = null;
    if ($fontName === '') $fontName = null;
    if ($brandName===''||mb_strlen($brandName,'UTF-8')>80||!preg_match('/^#[0-9a-f]{6}$/D',$primary)||!preg_match('/^#[0-9a-f]{6}$/D',$secondary)||
        !in_array($mode,['light','dark'],true)||$font!=='custom'||
        !($fontUrl===null||(is_string($fontUrl)&&preg_match('#^/uploads/fonts/[a-f0-9]{32}\.(woff|woff2|ttf|otf)$#D',$fontUrl)))||
        !($fontName===null||(is_string($fontName)&&mb_strlen($fontName,'UTF-8')<=120))||
        $fontSize===false||$fontSize<13||$fontSize>20||$cardRadius===false||$cardRadius<8||$cardRadius>28||
        $buttonRadius===false||$buttonRadius<6||$buttonRadius>24||
        !($logoUrl===null||(is_string($logoUrl)&&preg_match('#^/uploads/appearance/[a-f0-9]{32}\.(png|jpg|webp)$#D',$logoUrl)))) {
        json_response(['ok'=>false,'error'=>'invalid_appearance','message'=>'یکی از مقادیر ظاهر معتبر نیست'],422);
    }
    $settings=['brandName'=>$brandName,'primary'=>$primary,'secondary'=>$secondary,'mode'=>$mode,'fontFamily'=>'custom','fontUrl'=>$fontUrl,'fontName'=>$fontName,'fontSize'=>$fontSize,'cardRadius'=>$cardRadius,'buttonRadius'=>$buttonRadius,'logoUrl'=>$logoUrl];
    $encoded=json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$pdo->prepare('INSERT INTO app_appearance_settings (id,settings,updated_by) VALUES (1,?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings),updated_by=VALUES(updated_by)');
    $stmt->execute([$encoded,(int)$actor['id']]);
    audit($pdo,(int)$actor['id'],'appearance_updated','appearance','1',['mode'=>$mode,'fontFamily'=>$font]);
    json_response(['ok'=>true,'settings'=>$settings]);
}
if ($method === 'POST' && $path === '/appearance/reset') {
    $actor=require_role($pdo,['manager']); require_csrf(); $pdo->exec('DELETE FROM app_appearance_settings WHERE id=1');
    audit($pdo,(int)$actor['id'],'appearance_reset','appearance','1');
    json_response(['ok'=>true,'settings'=>['brandName'=>'صندوق فروشگاهی','primary'=>'#c2410c','secondary'=>'#1f6b4a','mode'=>'light','fontFamily'=>'custom','fontUrl'=>null,'fontName'=>null,'fontSize'=>15,'cardRadius'=>16,'buttonRadius'=>12,'logoUrl'=>null]]);
}

if ($method === 'POST' && $path === '/appearance/font') {
    $actor=require_role($pdo,['manager']); require_csrf();
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>7200000) json_response(['ok'=>false,'error'=>'font_too_large','message'=>'حجم فایل فونت بیش از حد مجاز است'],413);
    $body=request_json(); $encodedFont=$body['font']??''; $fileName=basename((string)($body['fileName']??'font'));
    if (!is_string($encodedFont)||$encodedFont===''||strlen($encodedFont)>7100000) json_response(['ok'=>false,'error'=>'invalid_font'],422);
    $binary=base64_decode($encodedFont,true);
    if (!is_string($binary)||strlen($binary)<4||strlen($binary)>5242880) json_response(['ok'=>false,'error'=>'invalid_font','message'=>'حجم فونت باید حداکثر ۵ مگابایت باشد'],422);
    $signatures=['woff'=>substr($binary,0,4)==='wOFF','woff2'=>substr($binary,0,4)==='wOF2','ttf'=>substr($binary,0,4)==="\x00\x01\x00\x00"||substr($binary,0,4)==='true','otf'=>substr($binary,0,4)==='OTTO'];
    $extension=null; foreach($signatures as $ext=>$valid){if($valid){$extension=$ext;break;}}
    if ($extension===null) json_response(['ok'=>false,'error'=>'invalid_font','message'=>'محتوای فایل فونت معتبر نیست؛ WOFF، WOFF2، TTF یا OTF بارگذاری کنید'],422);
    $uploadDir=dirname(__DIR__,2).'/public/uploads/fonts';
    if (!is_dir($uploadDir)&&!mkdir($uploadDir,0755,true)&&!is_dir($uploadDir)) json_response(['ok'=>false,'error'=>'font_storage_unavailable'],500);
    $filename=bin2hex(random_bytes(16)).'.'.$extension; $target=$uploadDir.'/'.$filename;
    if(file_put_contents($target,$binary,LOCK_EX)===false) json_response(['ok'=>false,'error'=>'font_storage_failed'],500);
    @chmod($target,0644);
    $url='/uploads/fonts/'.$filename; $safeName=mb_substr(preg_replace('/[^\p{L}\p{N}._ -]/u','',$fileName)?:'فونت اختصاصی',0,120,'UTF-8');
    audit($pdo,(int)$actor['id'],'appearance_font_uploaded','appearance',null,['extension'=>$extension,'bytes'=>strlen($binary)]);
    json_response(['ok'=>true,'font_url'=>$url,'font_name'=>$safeName],201);
}

if ($method === 'POST' && $path === '/appearance/logo') {
    $actor=require_role($pdo,['manager']); require_csrf();
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>800000) json_response(['ok'=>false,'error'=>'logo_too_large'],413);
    $body=request_json(); $encodedImage=$body['image']??'';
    if (!is_string($encodedImage)||$encodedImage===''||strlen($encodedImage)>700000) json_response(['ok'=>false,'error'=>'invalid_logo'],422);
    $binary=base64_decode($encodedImage,true);
    if (!is_string($binary)||strlen($binary)<1||strlen($binary)>524288) json_response(['ok'=>false,'error'=>'invalid_logo','message'=>'فایل لوگو معتبر یا در محدوده حجم مجاز نیست'],422);
    $imageInfo=@getimagesizefromstring($binary); $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->buffer($binary);
    $extensions=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    if (!is_array($imageInfo)||!isset($extensions[$mime])||($imageInfo['mime']??'')!==$mime||
        (int)$imageInfo[0]<1||(int)$imageInfo[1]<1||(int)$imageInfo[0]>2000||(int)$imageInfo[1]>2000) {
        json_response(['ok'=>false,'error'=>'invalid_logo','message'=>'فقط تصویر سالم PNG، JPG یا WebP تا ابعاد ۲۰۰۰ پیکسل پذیرفته می‌شود'],422);
    }
    $uploadDir=dirname(__DIR__,2).'/public/uploads/appearance';
    if (!is_dir($uploadDir)&&!mkdir($uploadDir,0755,true)&&!is_dir($uploadDir)) json_response(['ok'=>false,'error'=>'logo_storage_unavailable'],500);
    $filename=bin2hex(random_bytes(16)).'.'.$extensions[$mime]; $target=$uploadDir.'/'.$filename;
    if (file_put_contents($target,$binary,LOCK_EX)===false) json_response(['ok'=>false,'error'=>'logo_storage_failed'],500);
    @chmod($target,0644); $url='/uploads/appearance/'.$filename;
    audit($pdo,(int)$actor['id'],'appearance_logo_uploaded','appearance',null,['mime'=>$mime,'bytes'=>strlen($binary)]);
    json_response(['ok'=>true,'logo_url'=>$url],201);
}

