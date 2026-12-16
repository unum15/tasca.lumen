<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Http\Request;

class Controller extends BaseController
{
    use ValidatesRequests;

    protected $model_validation = [];
    protected $model_validation_required = [];
    protected $model_includes = [];
    
    public function validateModel($request, $validate_required = false){
        $this->validate($request, $this->model_validation);
        if($validate_required){
            $this->validate($request, $this->model_validation_required);
        }
        return $request->only(array_keys($this->model_validation));
    }
    
    public function validateIncludes($includes){
        if($includes == ""){
                return [];
        }
        $includes_array = explode(',', $includes);
        return array_intersect($includes_array, $this->model_includes);
    }

    // Checks the ids of linked records (e.g. 'contacts') before anything is saved.
    // sync() removes the old links before it adds the new ones, so one blank id, or
    // an object where an id belongs, deleted the record's links and then failed.
    protected function validateLinks(Request $request, $field, $table)
    {
        $message = 'The linked ' . $field . ' could not be read. Reload the page and try again.';
        $this->validate(
            $request,
            [$field => 'nullable|array', $field . '.*' => 'required|integer|exists:' . $table . ',id'],
            [$field . '.array' => $message, $field . '.*.required' => $message, $field . '.*.integer' => $message, $field . '.*.exists' => $message]
        );
    }
}
