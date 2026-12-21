<?php
namespace App\Http\Controllers;
use App\Services\BusinessBackupService;
use App\Services\ExpenseCategoryConversionService;
use App\Services\ExpenseDuplicateCleanupService;
use App\Services\ExpenseReplacementApplyService;
use App\Services\ExpenseReplacementPreviewService;
use App\Services\SimilarExpenseDuplicateReportService;
use Illuminate\Http\Request;
class DataToolsController extends Controller {
 public function index(){return view('settings.data-tools',['report'=>null,'duplicates'=>null,'similar'=>null,'conversion'=>null]);}
 public function backup(Request $request,BusinessBackupService $svc){
  $request->validate(['confirmed'=>'accepted']);
  $biz=auth()->user()->business; $path=$svc->create($biz->id,$biz->name);
  return response()->download($path)->deleteFileAfterSend(true);
 }
 public function preview(Request $request,ExpenseReplacementPreviewService $svc){
  $request->validate(['csv'=>'required|file|max:5120']);
  $report=$svc->preview(auth()->user()->business_id,file_get_contents($request->file('csv')->getRealPath()));
  return view('settings.data-tools',['report'=>$report,'duplicates'=>null,'similar'=>null,'filename'=>$request->file('csv')->getClientOriginalName()]);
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

 public function duplicatePreview(ExpenseDuplicateCleanupService $svc){
  $duplicates=$svc->preview(auth()->user()->business_id);
  return view('settings.data-tools',['report'=>null,'duplicates'=>$duplicates,'similar'=>null]);
 }
 public function duplicateApply(Request $request,ExpenseDuplicateCleanupService $svc){
  $request->validate(['confirmed'=>'accepted']);
  try{
   $r=$svc->apply(auth()->user()->business_id,auth()->id(),$request->ip());
  }catch(\RuntimeException $e){
   return redirect()->route('settings.data-tools')->with('error',$e->getMessage());
  }
  $msg=$r['removed_count']===0
   ? 'No approved similar fabric duplicates found; nothing was changed (already cleaned).'
   : 'Similar fabric duplicate cleanup applied: removed '.$r['removed_count'].' imported CSV row(s) (৳'.number_format($r['removed_total'],2).'); MAT-linked originals kept.';
  return redirect()->route('settings.data-tools')->with('success',$msg);
 }

 public function similarPreview(SimilarExpenseDuplicateReportService $svc){
  $similar=$svc->report(auth()->user()->business_id);
  return view('settings.data-tools',['report'=>null,'duplicates'=>null,'similar'=>$similar]);
 }
 public function similarDownload(SimilarExpenseDuplicateReportService $svc){
  $similar=$svc->report(auth()->user()->business_id);
  return response($svc::csv($similar),200,[
   'Content-Type'=>'text/csv; charset=UTF-8',
   'Content-Disposition'=>'attachment; filename="leen-similar-expense-duplicates-2026-06-to-2026-12.csv"',
  ]);
 }
 public function similarRemove(Request $request,SimilarExpenseDuplicateReportService $svc){
  $request->validate(['confirmed'=>'accepted','selected'=>'required|array|min:1','selected.*'=>'required|string|max:191']);
  try{
   $r=$svc->removeSelected(auth()->user()->business_id,auth()->id(),$request->input('selected',[]),$request->ip());
  }catch(\RuntimeException $e){
   return redirect()->route('settings.data-tools')->with('error',$e->getMessage());
  }
  $msg=$r['removed_count']===0
   ? 'Ticked duplicate(s) were already removed; nothing was changed.'
   : 'Removed '.$r['removed_count'].' ticked imported duplicate row(s) (৳'.number_format($r['removed_total'],2).'); protected/linked originals kept.';
  if($r['already_removed_count']>0 && $r['removed_count']>0){
   $msg.=' '.$r['already_removed_count'].' ticked row(s) were already removed.';
  }
  return redirect()->route('settings.data-tools')->with('success',$msg);
 }
 public function conversionPreview(ExpenseCategoryConversionService $svc){
  $conversion=$svc->preview(auth()->user()->business_id);
  return view('settings.data-tools',['report'=>null,'duplicates'=>null,'similar'=>null,'conversion'=>$conversion]);
 }
 public function conversionApply(Request $request,ExpenseCategoryConversionService $svc){
  $request->validate(['confirmed'=>'accepted']);
  try{
   $r=$svc->apply(auth()->user()->business_id,auth()->id(),$request->ip());
  }catch(\RuntimeException $e){
   return redirect()->route('settings.data-tools')->with('error',$e->getMessage());
  }
  $parts=array_map(fn($g)=>$g['target'].' '.$g['count'].' / ৳'.number_format($g['total'],2),$r['groups']);
  $msg='Expense categories converted: '.$r['converted_count'].' row(s) (৳'.number_format($r['converted_total'],2).') moved into 4 categories — '
   .implode('; ',$parts).'. Salary & Wages '.$r['salary_count'].' row(s) (৳'.number_format($r['salary_total'],2).') untouched. Old categories kept.';
  return redirect()->route('settings.data-tools')->with('success',$msg);
 }
}
