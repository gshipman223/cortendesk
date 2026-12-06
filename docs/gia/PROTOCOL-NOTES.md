<!-- Modified by GIA Consulting -->
# Protocol v1 implementation notes

* Section 4 commits a token hash and returns the bearer once. If the response is lost after commit, a retry returns already_enrolled. The specified recovery is an audited admin reset. Device ID and UUID establish continuity only. They provide no cryptographic proof of device possession during enrollment.
* Sections 2 and 3 require retransmission until a report arrives and rejection of previously seen jobs. A lost received report can therefore produce a replay rejection while the original execution is still running. The contract needs a precedence rule before either side treats that rejection as a definitive execution outcome.
* Section 3 defines idempotency by job ID and state. Multiple progress reports in the downloading state can contain different byte counts. The contract leaves ordering and progress updates for those reports unspecified.
