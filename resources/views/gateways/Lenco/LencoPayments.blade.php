<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Lenco Payment</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script src="https://pay.lenco.co/js/v1/inline.js"></script>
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
                                alert("✅ Bitcoin withdrawal created successfully! Scan the QR code using your wallet to receive the payment. The QRCode expires after 10 minutes.");

                                if (data.qr_code_path) {
                                    const qrContainer = document.createElement("div");
                                    qrContainer.style.cssText = "text-align: center; padding: 20px;";

                                    const heading = document.createElement("h3");
                                    heading.textContent = "Scan this QR code with your Lightning wallet:";
                                    qrContainer.appendChild(heading);

                                    const img = document.createElement("img");
                                    img.src = "/images/qrcodes/" + encodeURIComponent(data.qr_code_path);
                                    img.style.cssText = "max-width: 400px; margin: 20px auto; display: block;";
                                    qrContainer.appendChild(img);

                                    const label = document.createElement("p");
                                    label.textContent = "Or copy this Lightning invoice:";
                                    qrContainer.appendChild(label);

                                    const lnurlText = document.createElement("p");
                                    lnurlText.style.cssText = "word-break: break-all; padding: 10px; background: #f0f0f0; border-radius: 5px;";
                                    lnurlText.textContent = data.lnurl || "";
                                    qrContainer.appendChild(lnurlText);

                                    const linkWrap = document.createElement("div");
                                    linkWrap.style.marginTop = "20px";
                                    const walletLink = document.createElement("a");
                                    walletLink.href = "lightning:" + (data.lnurl || "");
                                    walletLink.textContent = "Open in Wallet";
                                    walletLink.style.cssText = "display: inline-block; padding: 10px 20px; background-color: #F7931A; color: white; text-decoration: none; border-radius: 5px; font-weight: bold;";
                                    linkWrap.appendChild(walletLink);
                                    qrContainer.appendChild(linkWrap);

                                    document.body.appendChild(qrContainer);
                                }
                            } else {
                                alert("⚠️ " + (data.message || "Payment verification failed."));
                            }
                        })
                        .catch(error => {
                            console.error("Fetch error:", error);
                            alert("❌ Something went wrong. Try again.");
                        });
                },

                onClose: function () {
                    alert('Payment was not complete, please try again.');
                    window.location.href = "/";
                },
                onConfirmationPending: function () {
                    alert('Your subscription will complete when payment is confirmed.');
                },
            });
        }

        window.addEventListener('DOMContentLoaded', makePaymentsWithLenco);
    </script>
</body>

</html>