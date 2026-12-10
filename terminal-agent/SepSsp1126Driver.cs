public sealed class SepSsp1126Driver : ITerminalDriver {
    public string Code => "sep_ssp1126";

    public SepSsp1126Driver(string driversDirectory) { }

    public Task<TerminalResult> PayAsync(TerminalJob job, CancellationToken cancellationToken) {
        cancellationToken.ThrowIfCancellationRequested();
        // The vendor TLB does not match the guessed signatures in the first bridge draft.
        // Fail closed until the exact SDK contract is verified against the installed assembly.
        return Task.FromResult(new TerminalResult {
            Status = "cancelled",
            ResponseCode = "SSP1126_SDK_API_NOT_VERIFIED",
            ResponseMessage = "فرمان خرید ارسال نشد؛ درایور SDK هنوز تأیید نشده است. هیچ مبلغی از طریق این درخواست به کارتخوان ارسال نشده و پایانه برای درخواست بعدی قفل نمی‌ماند."
        });
    }
}
