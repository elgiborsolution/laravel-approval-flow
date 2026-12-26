<?php

namespace ESolution\ApprovalFlow\Events;

/** A step has no eligible approver: the requester is its only approver and no fallback_approver is set (outbox type `approval.needs_attention`). */
final class ApprovalNeedsAttention extends ApprovalEvent {}
