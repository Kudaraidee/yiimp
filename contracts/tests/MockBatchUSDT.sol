// SPDX-License-Identifier: MIT
pragma solidity ^0.8.30;
// Test chain only: injected at the USDT address in an isolated EVM genesis.
contract MockBatchUSDT {
    mapping(address => uint256) public balanceOf;
    mapping(address => mapping(address => uint256)) public allowance;
    address public failRecipient;
    bool public returnFalse;
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    function mint(address to, uint256 value) external { balanceOf[to] += value; }
    function setFailure(address to, bool fail) external { failRecipient = to; returnFalse = fail; }
    function approve(address spender, uint256 value) external returns (bool) {
        allowance[msg.sender][spender]=value; emit Approval(msg.sender,spender,value); return true;
    }
    function transferFrom(address from,address to,uint256 value) external returns (bool) {
        require(to!=failRecipient,"forced failure");
        if (returnFalse) return false;
        allowance[from][msg.sender]-=value;balanceOf[from]-=value;balanceOf[to]+=value;
        emit Transfer(from,to,value);return true;
    }
}
