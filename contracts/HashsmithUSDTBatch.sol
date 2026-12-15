// SPDX-License-Identifier: MIT
pragma solidity ^0.8.30;

/// @notice Atomic, sender-restricted BEP-20 USDT payouts. Never holds user funds.
contract HashsmithUSDTBatch {
    address public constant TOKEN = 0x55d398326f99059fF775485246999027B3197955;
    uint256 public constant MAX_RECIPIENTS = 50;
    address public immutable sender;
    mapping(bytes32 => bool) public paidBatches;
    bool private entered;

    error Unauthorized();
    error InvalidBatch();
    error TransferFailed(uint256 index);
    event BatchPaid(bytes32 indexed batchId, address indexed sender, uint256 count, uint256 total);

    constructor(address sender_) {
        if (sender_ == address(0) || sender_ == TOKEN || TOKEN.code.length == 0) revert InvalidBatch();
        sender = sender_;
    }

    function executeBatch(bytes32 batchId, address[] calldata recipients, uint256[] calldata amounts) external {
        if (msg.sender != sender || block.chainid != 56) revert Unauthorized();
        uint256 count = recipients.length;
        if (entered || batchId == bytes32(0) || paidBatches[batchId] || count == 0 ||
            count > MAX_RECIPIENTS || count != amounts.length) revert InvalidBatch();
        entered = true;
        paidBatches[batchId] = true;
        uint256 total;
        for (uint256 i; i < count; ++i) {
            address recipient = recipients[i];
            if (recipient == address(0) || recipient == sender || recipient == address(this) || amounts[i] == 0) revert InvalidBatch();
            for (uint256 j; j < i; ++j) if (recipients[j] == recipient) revert InvalidBatch();
            total += amounts[i];
            (bool ok, bytes memory result) = TOKEN.call(
                abi.encodeWithSignature("transferFrom(address,address,uint256)", sender, recipient, amounts[i])
            );
            if (!ok || (result.length != 0 && (result.length != 32 || !abi.decode(result, (bool))))) revert TransferFailed(i);
        }
        entered = false;
        emit BatchPaid(batchId, sender, count, total);
    }
}
