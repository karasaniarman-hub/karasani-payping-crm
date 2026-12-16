# KARASANI CRM — PayPing Role Permissions
This document records only explicitly agreed permissions. All other permissions must be checked against the CRM's actual ACL; do not infer new permissions from this document.

| Role | Agreed permission / behavior |
|---|---|
| Superadmin | Enable/disable salesperson payment links, independently from order-SMS settings |
| Salesperson | Create orders using existing CRM types; for cash orders, link accompanies order SMS when enabled by superadmin |
| Driver | View payment status; for unpaid cash orders choose POS or link; enter customer-provided destination number; record delivery using existing workflow |
| Accounting supervisor | View and track transactions, balances, partial payments, SMS, reminders, and history in accounting panel |
| Sales supervisor | Does not control the salesperson link toggle; that control belongs in the superadmin panel |

## Security restrictions
- Viewing payment history does not grant access to raw PayPing keys.
- Raw keys are accessible only to an authorized service/process with least privilege.
- This document does not change salesperson, supervisor, or territory assignment.
