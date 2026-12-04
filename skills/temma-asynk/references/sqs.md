# Asynk with SQS

Details on the SQS transport of Asynk (see the "Retries" section of the `temma-asynk`
skill for the behavior of new attempts and of tasks put aside).

Without `retries`, SQS messages are not modified after a failure: they are delivered
again after their visibility timeout, until the end of the retention period of the queue
(or until they go to the dead-letter queue). Only standard SQS queues are supported (not
FIFO queues); they deliver each message at least once (a message can occasionally be
delivered twice, and each delivery counts as an attempt): tasks should be idempotent.
The visibility timeout of the SQS queue must be longer than the longest task (or the
task must call `touch()`, see "Long tasks" in the skill): otherwise, the message is
delivered again while it is processed. With `retries`, set the retention period of the
queue and of its dead-letter queue to 14 days (the maximum): a message put aside is
hidden about 12 hours at each reception, and the copies of failed tasks are new
messages, so with the default retention (4 days) they can be deleted before reaching the
dead-letter queue. A redrive of the dead-letter queue (AWS console,
`StartMessageMoveTask`) doesn't replay the copies marked as failed: they are put aside
again without being processed. To replay them, read the dead-letter queue and create the
tasks again with `createTask()` (the JSON body of each message contains the `target`,
`action` and `data` keys). The tasks waiting for a new attempt, the messages put aside
and the copies marked as failed stay "in flight" in the queue; SQS limits a standard
queue to about 120,000 messages in flight, beyond which the reception fails (`OverLimit`
error) or doesn't return any message, so no task is processed: configure a dead-letter
queue, monitor the number of messages in flight (`processing` in `stats`), and prefer
Beanstalkd for high volumes.

With SQS, retries need a recent AWS SDK (3.306.2 or later; older versions silently ignore
the `MessageSystemAttributeNames` parameter used to get the number of receptions, so
the first delay would always be used). The version is not checked by Temma. IAM
permissions used by Asynk: `sqs:SendMessage` (`createTask()`, copies marked as failed),
`sqs:ReceiveMessage`, `sqs:DeleteMessage`, `sqs:ChangeMessageVisibility` (new attempts,
messages put aside, `touch()`) and `sqs:GetQueueAttributes` (`stats`); a queue encrypted
with a customer managed KMS key also needs `kms:GenerateDataKey` and `kms:Decrypt`.
