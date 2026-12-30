<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicSalesEnquiryRequest;
use App\Services\ChatbotFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PublicAssistanceController extends Controller
{
    public function show(ChatbotFlowService $chatbot): View
    {
        abort_unless($chatbot->websiteAvailable(), 404);

        return view('public.assistance', [
            'state' => $chatbot->websiteState(),
            'canRequestSales' => $chatbot->salesAssignee() !== null,
            'canRequestService' => $chatbot->serviceAssignee() !== null,
            'submissionKey' => (string) Str::uuid(),
        ]);
    }

    public function store(PublicSalesEnquiryRequest $request, ChatbotFlowService $chatbot): RedirectResponse
    {
        $result = $chatbot->captureWebsiteSalesEnquiry($request->validated());
        $scheduled = $result['outcome'] !== 'unavailable';

        return redirect()->route('public.assistance')->with(
            $scheduled ? 'sales_enquiry_received' : 'sales_enquiry_unavailable',
            $this->salesResponse($chatbot, $scheduled),
        );
    }

    private function salesResponse(ChatbotFlowService $chatbot, bool $scheduled): string
    {
        return $scheduled
            ? ($chatbot->salesNotice() ?? 'Thank you. Your sales enquiry has been received.')
            : 'We could not arrange a sales callback from this request.';
    }

    public function storeServiceCallback(PublicSalesEnquiryRequest $request, ChatbotFlowService $chatbot): RedirectResponse
    {
        $chatbot->captureServiceCallback($request->validated(), channel: 'website');

        return redirect()->route('public.assistance')->with('service_callback_received', true);
    }

    public function chat(Request $request, ChatbotFlowService $chatbot): JsonResponse
    {
        abort_unless($chatbot->websiteAvailable(), 404);

        $input = $request->validate([
            'action' => ['required', Rule::in(['welcome', 'select_sales', 'select_service', 'submit_sales_enquiry', 'submit_service_callback'])],
        ]);
        $state = $chatbot->websiteState();

        if ($input['action'] === 'welcome') {
            return response()->json([
                'data' => [
                    'messages' => [$state['welcome']],
                    'options' => $state['options'],
                    'form' => null,
                    'contact' => null,
                    'notice' => null,
                ],
            ]);
        }

        if ($input['action'] === 'select_sales') {
            abort_unless($state['sales']['enabled'], 404);

            return response()->json([
                'data' => [
                    'messages' => [$state['sales']['info']],
                    'options' => [
                        ...($state['service']['enabled'] ? [['id' => 'select_service', 'label' => 'Service']] : []),
                        ['id' => 'welcome', 'label' => 'Main menu'],
                    ],
                    'form' => $state['sales']['can_request_callback'] ? 'sales' : null,
                    'contact' => $state['sales']['contact'] !== null
                        ? ['label' => 'Call Mahindra Sales', 'value' => $state['sales']['contact'], 'href' => 'tel:'.$state['sales']['contact']]
                        : null,
                    'notice' => null,
                ],
            ]);
        }

        if ($input['action'] === 'select_service') {
            abort_unless($state['service']['enabled'], 404);

            $messages = $state['service']['contact'] !== null
                ? ['Contact Mahindra Service at '.$state['service']['contact'].'.']
                : ['Request a callback from the Mahindra Service team below.'];

            return response()->json([
                'data' => [
                    'messages' => $messages,
                    'options' => [
                        ...($state['sales']['enabled'] ? [['id' => 'select_sales', 'label' => 'Sales']] : []),
                        ['id' => 'welcome', 'label' => 'Main menu'],
                    ],
                    'form' => $state['service']['can_request_callback'] ? 'service' : null,
                    'contact' => $state['service']['contact'] !== null
                        ? ['label' => 'Call Mahindra Service', 'value' => $state['service']['contact'], 'href' => 'tel:'.$state['service']['contact']]
                        : null,
                    'notice' => $state['service']['notice'],
                ],
            ]);
        }

        $formInput = $request->validate(app(PublicSalesEnquiryRequest::class)->rules());

        if ($input['action'] === 'submit_sales_enquiry') {
            $result = $chatbot->captureWebsiteSalesEnquiry($formInput);

            return response()->json([
                'data' => [
                    'messages' => [$this->salesResponse($chatbot, $result['outcome'] !== 'unavailable')],
                    'options' => $state['options'],
                    'form' => null,
                    'contact' => null,
                    'notice' => null,
                ],
            ]);
        }

        $chatbot->captureServiceCallback($formInput, channel: 'website');

        return response()->json([
            'data' => [
                'messages' => [$chatbot->serviceCallbackConfirmation()],
                'options' => $state['options'],
                'form' => null,
                'contact' => null,
                'notice' => null,
            ],
        ]);
    }
}
