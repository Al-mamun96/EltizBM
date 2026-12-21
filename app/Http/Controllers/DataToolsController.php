<?php
namespace App\Http\Controllers;
use App\Services\BusinessBackupService;
use App\Services\ExpenseReplacementApplyService;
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
 public function apply(Request $request,ExpenseReplacementApplyService $svc){
  $request->validate(['csv'=>'required|file|max:5120','confirmed'=>'accepted']);
  try{
   $r=$svc->apply(auth()->user()->business_id,auth()->id(),file_get_contents($request->file('csv')->getRealPath()),$request->ip());
  }catch(\InvalidArgumentException $e){
   return redirect()->route('settings.data-tools')->with('error',$e->getMessage());
  }
  $msg='Expense replacement applied: removed '.$r['removed_count'].' old expense(s) (৳'.number_format($r['removed_total'],2).'), '
   .'imported '.$r['imported_count'].' CSV row(s) (৳'.number_format($r['imported_total'],2).'), '
   .'skipped '.$r['skipped_count'].' ('.$r['skipped_exact_protected'].' exact protected match, '.$r['skipped_already_imported'].' already imported), '
   .'protected '.$r['protected_count'].' row(s) (৳'.number_format($r['protected_total'],2).') kept. '
   .'Order, employee and production counts verified unchanged.';
  return redirect()->route('settings.data-tools')->with('success',$msg);
 }
 public function notInCsv(Request $request,ExpenseReplacementPreviewService $svc){
  $request->validate(['csv'=>'required|file|max:5120']);
  $report=$svc->preview(auth()->user()->business_id,file_get_contents($request->file('csv')->getRealPath()));
  $filename='leen-expenses-not-in-csv-'.$report['period']['from'].'-to-'.$report['period']['to'].'.csv';
  return response($svc::notInCsvCsv($report['not_in_csv']),200,[
   'Content-Type'=>'text/csv; charset=UTF-8',
   'Content-Disposition'=>'attachment; filename="'.$filename.'"',
  ]);
 }
}
