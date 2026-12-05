<?php

namespace App\Mails;

use App\Models\ContactMessage;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells AINET about a message from the Contact Us page. Reply-To is the
 * sender, so answering the email in Gmail goes straight back to them.
 */
class ContactMessageMail extends MailLayout
{
    protected ContactMessage $contact;

    public function __construct(ContactMessage $contact)
    {
        $this->contact = $contact;

        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->mailHelper->address(), $this->mailHelper->name()),
            to: config('mail.admin_email', 'theainet@gmail.com'),
            replyTo: [new Address($this->contact->email, $this->contact->name)],
            subject: 'Website message from ' . $this->contact->name
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mails.contact-message',
            with: [
                'contact' => [
                    'name' => $this->contact->name,
                    'email' => $this->contact->email,
                    'mobile' => $this->contact->mobile,
                    'message' => $this->contact->message,
                    'received_at' => $this->contact->created_at?->timezone('Asia/Kolkata')->format('j M Y, g:i A') . ' IST',
                ],
            ]
        );
    }
}
