<?php

namespace ESolution\ApprovalFlow\Events;

/** A step was rejected (outbox type `approval.rejected`). `state` is `rejected`, or `pending` when the workflow routed the request back to an earlier step. */
final class ApprovalRejected extends ApprovalEvent {}
