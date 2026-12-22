<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BusinessDocumentType;
use App\Services\Operations\BusinessDocumentRegister as Register;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessDocumentController extends Controller
{
    public function index(Request $request, Register $register)
    {
        $data=$request->validate([
            'type'=>['nullable',Rule::in(Register::TYPES)],'q'=>'nullable|string|max:200','search'=>'nullable|string|max:200',
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from',
            'template_id'=>'nullable|integer|min:1','page'=>'nullable|integer|min:1',
        ]);
        Register::requireAccess(false,$data['type']??null);
        $query=$register->visibleQuery()->when($data['type']??null,fn($q,$v)=>$q->where('type',$v))
            ->when($data['from']??null,fn($q,$v)=>$q->whereDate('document_on','>=',$v))
            ->when($data['to']??null,fn($q,$v)=>$q->whereDate('document_on','<=',$v))
            ->when($data['template_id']??null,fn($q,$v)=>$q->where('template_id',$v));
        if ($term=$data['q']??$data['search']??null) {
            $like='%'.str_replace(['!','%','_'],['!!','!%', '!_'],$term).'%';
            $query->where(fn($q)=>$q->whereRaw("number LIKE ? ESCAPE '!'",[$like])->orWhereRaw("counterparty LIKE ? ESCAPE '!'",[$like]));
        }
        return $query->orderByDesc('document_on')->orderByDesc('id')->paginate(30)->through(fn($doc)=>$register->serialize($doc));
    }

    public function show(Register $register,int $id)
    {
        Register::requireAccess();
        $doc=$register->visibleQuery()->findOrFail($id);
        return ['data'=>$register->serialize($doc)];
    }

    public function sources(Request $request,Register $register)
    {
        $data=$request->validate([
            'type'=>['required',Rule::in(Register::TYPES)],
            'source_type'=>['nullable',Rule::in(Register::SOURCE_TYPES)],'q'=>'nullable|string|max:200','page'=>'nullable|integer|min:1',
        ]);
        Register::requireAccess(false,$data['type']);
        return $register->sourceSearch($data['type'],$data['source_type']??null,$data['q']??null);
    }

    public function save(Request $request,Register $register,?int $id=null)
    {
        $data=$request->validate([
            'type'=>['required',Rule::in(Register::TYPES)],'number'=>'required|string|max:100','document_on'=>'required|date_format:Y-m-d',
            'counterparty'=>'nullable|string|max:200','notes'=>'nullable|string|max:4000','amount'=>'nullable|string|max:24',
            'source_type'=>['nullable',Rule::in(Register::SOURCE_TYPES)],'source_id'=>'nullable|integer|min:1',
            'template_id'=>'nullable|integer|min:1','template_values'=>'nullable|array|max:40','attachment_id'=>'nullable|integer|min:1',
            'version'=>$id?'required|integer|min:1':'prohibited','shop_id'=>'prohibited',
        ]);
        $doc=$register->save($data,$request->user()->id,$id);
        return response()->json(['data'=>$register->serialize($doc)],$id?200:201);
    }

    public function types(Register $register)
    {
        Register::requireAccess();
        $register->initializeTemplates();
        return ['data'=>BusinessDocumentType::orderBy('id')->get()];
    }

    public function saveType(Request $request,Register $register,?int $id=null)
    {
        $data=$request->validate([
            'code'=>$id?'prohibited':['required','string','max:60','regex:/^[a-z][a-z0-9_]*$/D'],
            'label'=>'required|string|max:120','label_it'=>'required|string|max:120','active'=>'required|boolean',
            'fields'=>'present|array|max:40','fields.*'=>'required|array:key,label,label_it,type,required',
            'fields.*.key'=>['required','string','max:60','regex:/^[a-z][a-z0-9_]*$/D','distinct:strict'],
            'fields.*.label'=>'required|string|max:120','fields.*.label_it'=>'required|string|max:120',
            'fields.*.type'=>['required',Rule::in(['text','long_text','number','date','boolean'])],
            'fields.*.required'=>'required|boolean','version'=>$id?'required|integer|min:1':'prohibited','shop_id'=>'prohibited',
        ]);
        $template=$register->saveTemplate($data,$request->user()->id,$id);
        return response()->json(['data'=>$template],$id?200:201);
    }
}
