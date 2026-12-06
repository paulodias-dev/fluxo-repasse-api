<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\NativeStoreEvents;
use App\Services\NativeStoreNotificationAuth;
use App\Services\NativeStoreVerifier;
use Illuminate\Http\Request;

final class NativeStoreNotificationController
{
    public function apple(Request $request,NativeStoreNotificationAuth $auth,NativeStoreVerifier $verifier) {
        abort_unless(NativeStoreNotificationAuth::enabled()&&NativeStoreVerifier::configured('apple'),503);
        abort_if(strlen($request->getContent())>70000,413);
        $signed=$request->input('signedPayload');
        abort_unless(is_string($signed)&&strlen($signed)<=50000,422);
        try{$event=$auth->apple($signed,$verifier);}catch(\Throwable){abort(401,'Notificação Apple inválida.');}
        NativeStoreEvents::accept('apple',$event['id'],$event['reference']);
        return response()->noContent();
    }
    public function google(Request $request,NativeStoreNotificationAuth $auth) {
        abort_unless(NativeStoreNotificationAuth::enabled()&&NativeStoreVerifier::configured('google_play'),503);
        abort_if(strlen($request->getContent())>32000,413);
        $auth->google((string)$request->bearerToken());
        $subscription=(string)config('services.native_store.google_push_subscription');
        abort_unless($subscription!==''&&$request->input('subscription')===$subscription,403);
        $id=$request->input('message.messageId');$data=$request->input('message.data');
        abort_unless(is_string($id)&&preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$id)&&is_string($data)&&strlen($data)<=24000,422);
        $raw=base64_decode($data,true);
        $event=$raw===false?null:json_decode($raw,true,16);
        abort_unless(is_array($event)&&($event['packageName']??null)===config('services.native_store.google_package'),422);
        $reference=null;
        if(isset($event['subscriptionNotification']) || isset($event['voidedPurchaseNotification'])){
            $isVoided=isset($event['voidedPurchaseNotification']);
            $notification=$isVoided?$event['voidedPurchaseNotification']:$event['subscriptionNotification'];
            abort_unless(is_array($notification),422);
            if(!$isVoided||($notification['productType']??null)===1){
                $reference=$notification['purchaseToken']??null;
                abort_unless(is_string($reference)&&preg_match('/^[a-zA-Z0-9._~:\\-]{10,4096}$/D',$reference),422);
            }
        }
        NativeStoreEvents::accept('google_play',$id,$reference);
        return response()->noContent();
    }
}
