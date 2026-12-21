<?php
namespace App\Http\Controllers;
use App\Services\BusinessBackupService;
use App\Services\ExpenseReplacementPreviewService;
use Illuminate\Http\Request;
class DataToolsController extends Controller {
 public function index(){return view('settings.data-tools',['report'=>null]);}
 public function backup(Request $request,BusinessBackupService $svc){
  $request->validate(['confirmed'=>'accepted']);
  $biz=auth()->user()->business; $path=$svc->create($biz->id,$biz->name);
  return response()->download($path)->deleteFileAfterSend(true);
 }
 public function preview(Request $request,ExpenseReplacementPreviewService $svc){
  $request->validate(['csv'=>'required|file|max:5120']);
  $report=$svc->preview(auth()->user()->business_id,file_get_contents($request->file('csv')->getRealPath()));
  return view('settings.data-tools',['report'=>$report,'filename'=>$request->file('csv')->getClientOriginalName()]);
 }
}
