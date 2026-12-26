<?php

namespace ESolution\ApprovalFlow\Events;

/** All steps were approved, or an instant approval completed the instance (outbox type `approval.completed`). */
final class ApprovalCompleted extends ApprovalEvent {}
