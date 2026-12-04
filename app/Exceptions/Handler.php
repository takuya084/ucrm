<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->renderable(function (BillingIssueException $e, $request) {
            $payload=['code'=>$e->issueCode,'values'=>$e->issueValues];
            if($request->expectsJson()&&!$request->header('X-Inertia'))return response()->json(['message'=>$e->getMessage(),'errors'=>$e->errors(),'issue'=>\App\Services\Billing\IssueCatalog::describe($e->issueCode,$e->issueValues)],422);
            return redirect()->back()->withInput($request->except($this->dontFlash))->withErrors($e->errors(),$e->errorBag)->with('billing_issue',$payload);
        });
        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
