<?php

namespace App\Jobs;

use App\CentralLogics\Helpers;
use App\Mail\OrderVerificationMail;
use App\Mail\PlaceOrder;
use App\Mail\RefundRequest;
use App\Models\Admin;
use App\Models\Order;
use App\Services\OrderPaymentReceipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendOrderNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $orderId,
        public string $scenario = 'status_only',
        public ?string $recipientEmail = null,
        public ?string $recipientName = null,
    ) {}

    public function handle(): void
    {
        try {
            $order = Order::with(['customer', 'guest'])->find($this->orderId);
            if (! $order) {
                return;
            }

            match ($this->scenario) {
                'placed' => $this->handlePlaced($order),
                'paid_pending' => $this->handlePaidPending($order),
                'switched_to_cod' => $this->handleSwitchedToCod($order),
                'refund_requested' => $this->handleRefundRequested($order),
                'offline_submitted' => $this->handleOfflineSubmitted($order),
                'offline_info_updated' => $this->handleOfflineInfoUpdated($order),
                default => Helpers::send_order_notification($order),
            };
        } catch (\Throwable $e) {
            info(['SendOrderNotificationsJob', $this->orderId, $this->scenario, $e->getMessage()]);
        }
    }

    private function handlePlaced(Order $order): void
    {
        Helpers::send_order_notification($order);

        $email = $this->recipientEmail;
        $name = $this->recipientName;

        if (config('mail.status') && $email && $order->order_status == 'pending') {
            if (
                Helpers::get_mail_status('place_order_mail_status_user') == '1'
                && Helpers::getNotificationStatusData('customer', 'customer_order_notification', 'mail_status')
            ) {
                Mail::to($email)->send(new PlaceOrder($order->id));
            }

            if (
                config('order_delivery_verification') == 1
                && Helpers::get_mail_status('order_verification_mail_status_user') == '1'
                && Helpers::getNotificationStatusData('customer', 'customer_delivery_verification', 'mail_status')
            ) {
                Mail::to($email)->send(new OrderVerificationMail($order->otp, $name));
            }
        }
    }

    private function handlePaidPending(Order $order): void
    {
        Helpers::send_order_notification($order);
        OrderPaymentReceipt::send($order);

        $address = json_decode((string) $order->delivery_address, true);

        if (
            Helpers::getNotificationStatusData('customer', 'customer_delivery_verification', 'mail_status')
            && Helpers::get_mail_status('order_verification_mail_status_user') == 1
            && config('mail.status')
            && config('order_delivery_verification') == 1
        ) {
            if ($order->is_guest == 0 && $order->customer?->email) {
                Mail::to($order->customer->email)->send(new OrderVerificationMail($order->otp, $order->customer->f_name));
            } elseif ($order->is_guest == 1 && ! empty($address['contact_person_email'])) {
                Mail::to($address['contact_person_email'])->send(new OrderVerificationMail($order->otp, $order?->customer?->f_name));
            }
        }
    }

    private function handleSwitchedToCod(Order $order): void
    {
        Helpers::send_order_notification($order);

        $orderMailStatus = Helpers::get_mail_status('place_order_mail_status_user');
        $address = json_decode((string) $order->delivery_address, true);

        if (
            config('mail.status')
            && $orderMailStatus == '1'
            && Helpers::getNotificationStatusData('customer', 'customer_order_notification', 'mail_status')
        ) {
            if ($order->is_guest == 0 && $order->customer?->email) {
                Mail::to($order->customer->email)->send(new PlaceOrder($order->id));
            } elseif ($order->is_guest == 1 && ! empty($address['contact_person_email'])) {
                Mail::to($address['contact_person_email'])->send(new PlaceOrder($order->id));
            }
        }
    }

    private function handleRefundRequested(Order $order): void
    {
        $admin = Admin::where('role_id', 1)->first();
        $mailStatus = Helpers::get_mail_status('refund_request_mail_status_admin');

        if (
            config('mail.status')
            && ! empty($admin?->email)
            && $mailStatus == '1'
            && Helpers::getNotificationStatusData('admin', 'order_refund_request', 'mail_status')
        ) {
            Mail::to($admin->email)->send(new RefundRequest($order->id));
        }
    }

    private function handleOfflineSubmitted(Order $order): void
    {
        $data = [
            'title' => translate('Order_Notification'),
            'description' => translate('New order alert, confirm to proceed'),
            'order_id' => $order->id,
            'image' => '',
            'module_id' => $order->module_id,
            'order_type' => $order->order_type,
            'zone_id' => $order->zone_id,
            'type' => 'new_order',
        ];

        Helpers::send_push_notif_to_topic($data, 'admin_message', 'order_request', url('/') . '/admin/order/list/all');
    }

    private function handleOfflineInfoUpdated(Order $order): void
    {
        $userFcm = $order->is_guest ? $order->guest?->fcm_token : $order->customer?->cm_firebase_token;

        if (
            Helpers::getNotificationStatusData('customer', 'customer_order_notification', 'push_notification_status')
            && $userFcm
        ) {
            $data = [
                'title' => translate('Payment_Info'),
                'description' => translate('Your_offline_payment_info_updated_successfully'),
                'order_id' => $order->id,
                'image' => '',
                'type' => 'order_status',
            ];

            Helpers::send_push_notif_to_device($userFcm, $data);
            DB::table('user_notifications')->insert([
                'data' => json_encode($data),
                'user_id' => $order->user_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
