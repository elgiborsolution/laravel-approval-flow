<?php

namespace ESolution\ApprovalFlow\Events;

/** An approver returned the request to the requester for revision (outbox type `approval.returned`, state `returned`). */
final class ApprovalReturned extends ApprovalEvent {}
