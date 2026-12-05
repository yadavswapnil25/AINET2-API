<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Mail\Mail;
use App\Mails\ContactMessageMail;
use App\Models\ContactMessage;
use App\Traits\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The website's Contact Us form, and the admin's Contact Messages screen.
 */
class ContactController extends Controller
{
    use Response;

    /**
     * Save a message from the Contact Us page and email it to AINET.
     * Rules match the website form (src/utils/contactValidation.js).
     */
    public function store(Request $request)
    {
        // Bot trap: hidden "company" field that people never see. Pretend it worked.
        if (filled($request->input('company'))) {
            return $this->success('Thank you! Your message has been sent.', 201, []);
        }

        $request->merge([
            'name' => preg_replace('/\s+/u', ' ', trim((string) $request->input('name'))),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
            'mobile' => self::normaliseMobile((string) $request->input('mobile')),
            'message' => trim(str_replace("\r\n", "\n", (string) $request->input('message'))),
        ]);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\p{L}\p{M}]+(?:[ .\'\-]+[\p{L}\p{M}]+)*\.?$/u'],
            'email' => ['required', 'string', 'max:255', 'email:rfc,dns', 'regex:/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/'],
            // Indian mobile (10 digits, 6-9 first) or an international number with its country code.
            'mobile' => ['required', 'regex:/^(?:[6-9]\d{9}|\+(?!91)[1-9]\d{7,14})$/', 'not_regex:/^(\d)\1{9}$/'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'name.required' => 'Enter your name.',
            'name.min' => 'Enter your name using letters only, e.g. Priya Sharma.',
            'name.max' => 'Name must be 60 characters or fewer.',
            'name.regex' => 'Enter your name using letters only, e.g. Priya Sharma.',
            'email.required' => 'Enter your email address.',
            'email.email' => 'Enter a valid email address that can receive mail, e.g. name@gmail.com.',
            'email.regex' => 'Enter a valid email address, e.g. name@gmail.com.',
            'email.max' => 'Email address is too long.',
            'mobile.required' => 'Enter your mobile number.',
            'mobile.regex' => 'Enter a valid 10-digit mobile number, or an international number starting with + and the country code.',
            'mobile.not_regex' => 'Enter your real mobile number.',
            'message.required' => 'Write your message.',
            'message.min' => 'Your message is too short. Please write at least 10 characters.',
            'message.max' => 'Your message is too long. Please keep it under 2000 characters.',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $contact = ContactMessage::create($validator->validated() + ['ip_address' => $request->ip()]);

        // The message is saved either way; a mail problem must not lose it or show an error.
        try {
            Mail::site()->send(new ContactMessageMail($contact));
        } catch (Throwable $e) {
            Log::error('Contact message email failed', ['contact_message_id' => $contact->id, 'error' => $e->getMessage()]);
        }

        return $this->success("Thank you! Your message has been sent. We'll get back to you soon.", 201, []);
    }

    /**
     * Indian numbers become 10 digits (+91 / 91 / 0 removed); other numbers keep "+" and their country code.
     */
    public static function normaliseMobile(string $value): string
    {
        $value = trim($value);
        $international = str_starts_with($value, '+');
        $digits = preg_replace('/\D/', '', $value);

        if ($international && ! str_starts_with($digits, '91')) {
            return '+' . $digits;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                              */
    /* ------------------------------------------------------------------ */

    public function index(Request $request)
    {
        $query = ContactMessage::query();

        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('email', 'LIKE', "%{$search}%")
                    ->orWhere('mobile', 'LIKE', "%{$search}%")
                    ->orWhere('message', 'LIKE', "%{$search}%");
            });
        }
        if ($request->get('status') === 'unread') {
            $query->where('is_read', false);
        } elseif ($request->get('status') === 'read') {
            $query->where('is_read', true);
        }

        $sortOrder = strtolower((string) $request->get('sort_order')) === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);
        $messages = $query->orderBy('created_at', $sortOrder)->orderBy('id', $sortOrder)->paginate($perPage);

        return $this->success('Messages retrieved successfully', 200, [
            'messages' => $messages->items(),
            'pagination' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
                'from' => $messages->firstItem(),
                'to' => $messages->lastItem(),
            ],
            'counts' => [
                'all' => ContactMessage::count(),
                'unread' => ContactMessage::where('is_read', false)->count(),
            ],
        ]);
    }

    /**
     * One message; opening it marks it as read.
     */
    public function show($id)
    {
        $message = ContactMessage::find($id);
        if (! $message) {
            return $this->notFound();
        }
        if (! $message->is_read) {
            $message->update(['is_read' => true]);
        }

        return $this->success('Message retrieved successfully', 200, ['message' => $message]);
    }

    /**
     * Mark as read or unread.
     */
    public function update(Request $request, $id)
    {
        $message = ContactMessage::find($id);
        if (! $message) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), ['is_read' => 'required|boolean']);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        $message->update(['is_read' => $request->boolean('is_read')]);

        return $this->success('Message updated', 200, ['message' => $message]);
    }

    public function destroy($id)
    {
        $message = ContactMessage::find($id);
        if (! $message) {
            return $this->notFound();
        }
        $message->delete();

        return $this->success('Message deleted', 200, []);
    }

    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        $deleted = ContactMessage::whereIn('id', $request->ids)->delete();

        return $this->success('Messages deleted', 200, ['deleted_count' => $deleted]);
    }

    private function notFound()
    {
        return $this->error('Message not found', 404, ['message' => 'No message found with the given ID']);
    }
}
