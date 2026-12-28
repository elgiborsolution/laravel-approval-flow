<?php

namespace ESolution\ApprovalFlow\Events;

/** The requester resubmitted a returned request (outbox type `approval.resubmitted`, state `pending`). */
final class ApprovalResubmitted extends ApprovalEvent {}
