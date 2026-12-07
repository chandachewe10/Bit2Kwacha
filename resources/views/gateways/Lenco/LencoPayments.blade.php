<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Lenco Payment</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script src="https://pay.lenco.co/js/v1/inline.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body>

    <h3>Processing your payment...</h3>

    <script>
        function makePaymentsWithLenco() {
            const paymentReference = @json($data['reference']);

            LencoPay.getPaid({
                key: @json(config('services.lenco.public_key')),
                reference: paymentReference,
                email: @json($data['email'] ?? 'customer@bitkwik.com'),
                amount: @json($data['total_amount']),
                currency: "ZMW",
                channels: ["card", "mobile-money"],
                customer: {
                    firstName: @json($data['name'] ?? 'Customer'),
                    lastName: "",
                    phone: @json($data['phone'] ?? ''),
                },

                onSuccess: function (response) {
                    let formData = new FormData();
                    formData.append("_token", "{{ csrf_token() }}");
                    formData.append("reference", (response && response.reference) ? response.reference : paymentReference);
                    formData.append("payment_data", JSON.stringify(response || {}));
                    formData.append("amount", @json((string) $data['total_amount']));

                    fetch("{{ route('complete.subscription') }}", {
                        method: "POST",
                        headers: {
                            "Accept": "application/json"
                        },
                        body: formData,
                    })
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === "success") {
                                const sats = data.amount_sats
                                    ? Number(data.amount_sats).toLocaleString() + " sats"
                                    : "your sats";

                                Swal.fire({
                                    icon: "success",
                                    title: "Sats sent",
                                    text: "Check your wallet — " + sats + " have been sent to your Lightning invoice.",
                                    confirmButtonColor: "#F7931A",
                                    confirmButtonText: "Done",
                                }).then(function () {
                                    window.location.href = "/";
                                });
                            } else {
                                Swal.fire({
                                    icon: "warning",
                                    title: "Payment issue",
                                    text: data.message || "Payment verification failed.",
                                    confirmButtonColor: "#F7931A",
                                });
                            }
                        })
                        .catch(error => {
                            console.error("Fetch error:", error);
                            Swal.fire({
                                icon: "error",
                                title: "Something went wrong",
                                text: "Please try again or contact support with your payment reference.",
                                confirmButtonColor: "#F7931A",
                            });
                        });
                },

                onClose: function () {
                    Swal.fire({
                        icon: "info",
                        title: "Payment incomplete",
                        text: "Payment was not complete, please try again.",
                        confirmButtonColor: "#F7931A",
                    }).then(function () {
                        window.location.href = "/";
                    });
                },
                onConfirmationPending: function () {
                    Swal.fire({
                        icon: "info",
                        title: "Confirmation pending",
                        text: "Your purchase will complete when payment is confirmed.",
                        confirmButtonColor: "#F7931A",
                    });
                },
            });
        }

        window.addEventListener('DOMContentLoaded', makePaymentsWithLenco);
    </script>
</body>

</html>
